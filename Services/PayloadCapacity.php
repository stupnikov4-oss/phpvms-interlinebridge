<?php

namespace Modules\InterlineBridge\Services;

use App\Models\Aircraft;
use App\Models\SimBriefAirframe;
use Modules\InterlineBridge\Support\Meta;

/** All values in a load assessment use the site's weight unit (apart from SimBrief's per-person inputs). */
final class PayloadCapacity
{
    public static function factor(string $units): ?float
    {
        return match (strtolower($units)) {
            'kg', 'kgs' => 1.0,
            'lb', 'lbs' => Meta::LB_KG,
            default => null,
        };
    }

    public static function weight(int $lb, int $kg, float $factor): float
    {
        return ($lb > 0 ? $lb * Meta::LB_KG : $kg) / $factor;
    }

    public static function assess(array $form, Aircraft $aircraft, string $type, string $policy, int $share): array
    {
        $factor = self::factor($form['units']);
        $profile = self::profile($aircraft, $type);
        $profileFactor = self::factor((string) ($profile['wgtunits'] ?? ''));
        if ($factor === null || ($profileFactor === null && ($policy === Settings::ADDITIVE || $type !== $form['default_type']))) {
            return ['reason' => 'Weight limits for the selected SimBrief airframe are unavailable.'];
        }

        $hold = self::positive($aircraft->subfleet?->cargo_capacity) ?? self::positive($form['fare_capacity']);
        $maxCargo = self::nonnegative($profile['maxcargo'] ?? null);
        if ($maxCargo !== null && $profileFactor !== null) {
            $maxCargo = $maxCargo * $profileFactor / $factor;
            $hold = min($hold ?? $maxCargo, $maxCargo);
        }
        if ($hold === null) {
            return ['reason' => 'Cargo capacity is missing for the aircraft and its subfleet.'];
        }

        $pax = $form['pax'];
        if (!$form['pax_defined'] && !in_array($form['flight_type'], Freight::CARGO_TYPES, true)) {
            return ['reason' => 'The form would let SimBrief generate an unknown passenger load.'];
        }
        if (isset($profile['maxpax']) && is_numeric($profile['maxpax']) && $pax > (int) $profile['maxpax']) {
            return ['reason' => 'The generated passenger count exceeds the selected airframe limit.'];
        }
        $paxWeight = $form['pax_weight'];
        $bagWeight = $form['bag_weight'];
        if ($type !== $form['default_type'] && !setting('simbrief.use_standard_weights', false) && $pax > 0) {
            $profilePax = self::positive($profile['paxwgt'] ?? null);
            $profileBag = self::nonnegative($profile['bagwgt'] ?? null);
            if ($profilePax === null || $profileBag === null || $profileFactor === null) {
                return ['reason' => 'Passenger or baggage weights are missing for the selected SimBrief airframe.'];
            }
            $paxWeight = (int) ceil($profilePax * $profileFactor / Meta::LB_KG);
            $bagWeight = (int) ceil($profileBag * $profileFactor / Meta::LB_KG);
        }
        $baggage = max($form['baggage'], (int) ceil($pax * $bagWeight * Meta::LB_KG / $factor));
        $passengers = max($form['passengers'], (int) ceil($pax * $paxWeight * Meta::LB_KG / $factor));

        $aircraftMzfw = self::positive($aircraft->zfw?->toUnit($form['units']));
        $profileMzfw = self::profileWeight($profile, 'mzfw', $profileFactor, $factor);
        $mzfw = $profileMzfw === null ? $aircraftMzfw : min($profileMzfw, $aircraftMzfw ?? $profileMzfw);
        $empty = self::profileWeight($profile, 'oew', $profileFactor, $factor);
        $maxPayload = self::profileWeight($profile, 'maxpayload', $profileFactor, $factor);
        if ($mzfw !== null && $empty !== null) {
            $maxPayload = min($maxPayload ?? INF, $mzfw - $empty);
        }
        if ($policy === Settings::ADDITIVE && $maxPayload === null) {
            return ['reason' => 'The selected airframe has no reliable payload limit or OEW and MZFW.'];
        }

        $base = max($form['cargo'], $form['submitted_cargo']);
        $upper = min($hold - $baggage, ($maxPayload ?? INF) - $baggage - $passengers);
        if ($base > $upper) {
            return ['reason' => 'The generated load already exceeds a known cargo or payload limit.'];
        }

        // The stock SimBrief form sends freight in steps of 0.1 thousand weight units.
        $available = $policy === Settings::INCLUDED
            ? min($form['cargo'], $form['submitted_cargo'])
            : floor($upper / 100) * 100 - $base;

        return [
            'limit' => max(0, min($available, $hold * $share / 100)),
            'hold' => $hold,
            'max_payload' => $maxPayload,
            'mzfw' => $mzfw,
            'baggage' => $baggage,
            'pax_weight' => $paxWeight,
            'bag_weight' => $bagWeight,
            'base' => $base,
            'factor' => $factor,
        ];
    }

    private static function profile(Aircraft $aircraft, string $type): array
    {
        $profiles = SimBriefAirframe::query();
        if (str_contains($type, '_')) {
            $profiles->where('icao', $aircraft->icao)->where('airframe_id', $type);
        } else {
            $profiles->where('icao', $type)->whereNull('airframe_id')->where('name', 'Default');
        }

        return json_decode((string) $profiles->value('options'), true) ?: [];
    }

    private static function profileWeight(array $profile, string $key, ?float $profileFactor, float $factor): ?float
    {
        $weight = self::positive($profile[$key] ?? null);

        return $weight !== null && $profileFactor !== null ? $weight * $profileFactor / $factor : null;
    }

    public static function nonnegative(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) && (float) $value >= 0 ? (float) $value : null;
    }

    public static function positive(mixed $value): ?float
    {
        $number = self::nonnegative($value);

        return $number > 0 ? $number : null;
    }
}
