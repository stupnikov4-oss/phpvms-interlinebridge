<?php

namespace Modules\InterlineBridge\Services;

use App\Models\Aircraft;
use App\Models\Bid;
use App\Models\Enums\PirepState;
use App\Models\Pirep;
use App\Models\SimBrief;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Modules\InterlineBridge\Models\Lot;
use Modules\InterlineBridge\Models\PayloadPlan;
use Modules\InterlineBridge\Support\Meta;
use Throwable;

final class PayloadPlanning
{
    public const NOTICE = 'interlinebridge.payload.notice';

    public const PREPARATION_MINUTES = 15;

    private ?string $token = null;

    public function __construct(private Settings $settings, private Freight $freight) {}

    /** Capture the load already calculated by phpVMS, before its theme renders the SimBrief form. */
    public function capture(View $view): void
    {
        if (!$this->settings->on('claim') || $this->settings->payloadPolicy() === Settings::LEGACY) {
            return;
        }

        try {
            $data = $view->getData();
            $aircraft = $data['aircraft'] ?? null;
            $flight = $data['flight'] ?? null;
            if (!$aircraft instanceof Aircraft || !$flight || (int) ($data['user']->id ?? 0) !== (int) auth()->id()) {
                return;
            }
            if (!$this->freight->carries($flight->flight_type)) {
                return;
            }
            $bid = Bid::where('user_id', auth()->id())->where('flight_id', $flight->id)->first();
            if (!$bid) {
                return;
            }
            $cargo = PayloadCapacity::nonnegative($data['tcargoload'] ?? null);
            $pax = PayloadCapacity::nonnegative($data['tpaxfig'] ?? null);
            $paxWeight = PayloadCapacity::positive($data['pax_weight'] ?? null);
            $bagWeight = PayloadCapacity::nonnegative($data['bag_weight'] ?? null);
            $baggage = PayloadCapacity::nonnegative($data['tbagload'] ?? null);
            $passengers = PayloadCapacity::nonnegative($data['tpaxload'] ?? null);
            $units = (string) setting('units.weight');
            $cargoSheet = $data['cargo_load_sheet'] ?? null;
            if (in_array(null, [$cargo, $pax, $paxWeight, $bagWeight, $baggage, $passengers], true)
                || !is_array($cargoSheet) || PayloadCapacity::factor($units) === null
                || collect($cargoSheet)->contains(fn ($fare) => PayloadCapacity::nonnegative($fare['count'] ?? null) === null)
                || !is_string($data['actype'] ?? null)) {
                self::notice('phpVMS did not provide a complete, nonnegative generated load.');

                return;
            }
            $token = (string) Str::uuid();
            $form = [
                'token' => $token,
                'bid' => (int) $bid->id, 'user' => (int) $bid->user_id, 'flight' => (string) $bid->flight_id,
                'booked_aircraft' => (int) $bid->aircraft_id, 'aircraft' => (int) $aircraft->id,
                'origin' => (string) $flight->dpt_airport_id, 'destination' => (string) $flight->arr_airport_id,
                'registration' => (string) $aircraft->registration, 'units' => $units,
                'policy' => $this->settings->payloadPolicy(), 'default_type' => $data['actype'],
                'types' => array_merge([$data['actype']], collect($data['sbairframes'] ?? [])->pluck('airframe_id')->filter()->all()),
                'cargo' => $cargo, 'submitted_cargo' => round($cargo / 100) * 100,
                'pax' => (int) $pax, 'baggage' => $baggage, 'passengers' => $passengers,
                'pax_defined' => $pax > 0 || $cargo > 0,
                'flight_type' => $flight->flight_type,
                'pax_weight' => $paxWeight, 'bag_weight' => $bagWeight,
                'fare_capacity' => collect($cargoSheet)->max('capacity'),
            ];
            if (Cache::put('interlinebridge.payload.form.'.$token, $form, now()->addMinutes(30))) {
                $this->token = $token;
            }
        } catch (Throwable $e) {
            self::notice('The SimBrief load could not be read ('.class_basename($e).').');
        }
    }

    /** Append to the stock layout's script section after its own SimBrief script. */
    public function scripts(View $view): void
    {
        if ($this->token === null) {
            return;
        }
        $token = $this->token;
        $this->token = null;
        try {
            $script = view(Meta::VIEWS.'::blocks.payload', compact('token'))->render();
            $view->getFactory()->startSection('scripts');
            echo $script;
            $view->getFactory()->appendSection();
        } catch (Throwable $e) {
            self::notice('The theme could not attach the SimBrief payload integration.');
        }
    }

    public function prepare(Request $request): array
    {
        try {
            $token = $request->input('token');
            if (!is_string($token) || !Str::isUuid($token) || !$this->settings->on('claim')
                || $this->settings->payloadPolicy() === Settings::LEGACY) {
                return [];
            }
            $form = Cache::get('interlinebridge.payload.form.'.$token);
            if (!is_array($form) || $form['user'] !== (int) $request->user()?->id || $form['policy'] !== $this->settings->payloadPolicy()) {
                return self::skip('The stored SimBrief load is missing or has expired.');
            }
            if (!Schema::hasTable(Meta::PAYLOAD_PLANS) || !Schema::hasColumn(Meta::TABLE, 'payload_bid_id')) {
                return self::skip('The Interline payload migration is pending. Run the phpVMS module update.');
            }
            $lock = Cache::lock('interlinebridge.payload.bid.'.$form['bid'], 45);
            if (!$lock->get()) {
                return self::skip('Another SimBrief preparation is in progress for this booking.');
            }
            try {
                return $this->prepareLocked($request, $form);
            } finally {
                $lock->release();
            }
        } catch (Throwable $e) {
            return self::skip('SimBrief freight preparation failed ('.class_basename($e).').');
        }
    }

    private function prepareLocked(Request $request, array $form): array
    {
        $type = $request->input('type');
        $timestamp = filter_var($request->input('timestamp'), FILTER_VALIDATE_INT);
        $factor = PayloadCapacity::factor((string) $request->input('units'));
        $submitted = PayloadCapacity::nonnegative(str_replace(',', '', (string) $request->input('cargo', '0')));
        if (!in_array($type, $form['types'], true) || $factor !== PayloadCapacity::factor($form['units'])
            || $timestamp === false || abs(time() - $timestamp) > 120
            || $submitted === null || abs($submitted * 1000 - $form['submitted_cargo']) > 0.01
            || ($form['pax_defined'] && (string) $request->input('pax') !== (string) $form['pax'])
            || $request->filled('manualzfw')
            || $request->input('origin') !== $form['origin'] || $request->input('destination') !== $form['destination']
            || $request->input('registration') !== $form['registration']) {
            return self::skip('The SimBrief form uses a different route, aircraft, weight unit or dispatch options.');
        }

        $bid = Bid::find($form['bid']);
        $aircraft = Aircraft::find($form['aircraft']);
        if (!$bid || !$aircraft || $aircraft->registration !== $form['registration']
            || $bid->flight?->dpt_airport_id !== $form['origin'] || $bid->flight?->arr_airport_id !== $form['destination']
            || (int) $bid->aircraft_id !== $form['booked_aircraft']
            || $this->dispatched($form)
            || SimBrief::where('user_id', $form['user'])->where('flight_id', $form['flight'])->exists()) {
            return self::skip('The booking, aircraft or dispatch status changed. A new planning form is required.');
        }

        // Match the OFP identifier already produced by the phpVMS 7.0.13 SimBrief client.
        $ofp = $timestamp.'_'.md5($form['origin'].$form['destination'].$type);
        $previous = PayloadPlan::find($form['bid']);
        if ($previous?->ofp_id === $ofp) {
            $lots = $previous->load['lots'];
            if ($previous->state === PayloadPlan::SUBMITTED && ($previous->load['token'] ?? null) === $form['token']
                && Lot::where('payload_bid_id', $form['bid'])->whereIn('id', $lots)->where('state', Lot::CLAIMED)
                    ->whereNull('want')->count() === count($lots)) {
                return $previous->load['fields'];
            }

            return [];
        }
        $assessment = PayloadCapacity::assess($form, $aircraft, $type, $form['policy'], $this->settings->limit('share'));
        if (isset($assessment['reason'])) {
            return self::skip($assessment['reason']);
        }
        if ($assessment['limit'] <= 0) {
            return self::skip('The generated load leaves no room under the selected payload policy.');
        }

        $load = $form + $assessment + ['type' => $type, 'lots' => [], 'fields' => [], 'prepared_at' => now()->toDateTimeString()];
        $load['baggage'] = $assessment['baggage'];
        $plan = PayloadPlan::updateOrCreate(['bid_id' => $form['bid']], [
            'ofp_id' => $ofp, 'user_id' => $form['user'], 'flight_id' => $form['flight'],
            'aircraft_id' => $form['aircraft'], 'pirep_id' => null, 'state' => PayloadPlan::PREPARING,
            'load' => $load, 'created_at' => now(),
        ]);
        $attempt = PayloadPlan::whereKey($form['bid'])->where('ofp_id', $ofp)->where('state', PayloadPlan::PREPARING);
        $result = $this->freight->plan($plan);
        if (!$result['ran'] || $result['why'] !== '' || in_array($result['stopped'], ['auth', 'silent'], true)) {
            $attempt->update(['state' => PayloadPlan::DECLINED]);

            return self::skip('Freight could not be confirmed with the Bridge for this SimBrief generation.');
        }

        $reserved = 0.0;
        foreach (Lot::managed()->where('payload_bid_id', $form['bid'])->where('at', $form['origin'])->where('dest', $form['destination'])
            ->where('state', Lot::CLAIMED)->whereNull('want')->orderBy('id')->get() as $lot) {
            $weight = PayloadCapacity::weight($lot->lb, $lot->kg, $factor);
            if ($weight > 0 && $reserved + $weight <= $assessment['limit']) {
                $reserved += $weight;
                $load['lots'][] = $lot->id;
            }
        }
        if (!$load['lots'] || !Bid::whereKey($form['bid'])->exists() || $this->dispatched($form)) {
            $attempt->update(['state' => PayloadPlan::DECLINED]);

            return self::skip('No confirmed whole shipment fits this load, or the booking changed during preparation.');
        }

        if ($form['policy'] === Settings::ADDITIVE) {
            $cargo = (int) (ceil(($assessment['base'] + $reserved) / 100) * 100);
            $load['fields'] = [
                'cargo' => number_format($cargo / 1000, 1, '.', ''),
                'pax' => (string) $form['pax'],
                'paxwgt' => (int) round($assessment['pax_weight']),
                'bagwgt' => (int) round($assessment['bag_weight']),
            ];
        }
        if (!$attempt->update(['state' => PayloadPlan::SUBMITTED, 'load' => json_encode($load, JSON_THROW_ON_ERROR)])) {
            return self::skip('A newer SimBrief preparation replaced this load.');
        }

        return $load['fields'];
    }

    /** Reconcile from the OFP's actual weights. This listener only writes module data. */
    public function reconcile(SimBrief $brief): void
    {
        try {
            if ($brief->pirep_id || $this->settings->isCopy() || !Schema::hasTable(Meta::PAYLOAD_PLANS)) {
                return;
            }
            DB::transaction(function () use ($brief) {
                $plan = PayloadPlan::where('ofp_id', $brief->id)->lockForUpdate()->first();
                if (!$plan || $plan->pirep_id || !in_array($plan->state, [PayloadPlan::SUBMITTED, PayloadPlan::CONFIRMED], true)
                    || $this->dispatched($plan->load)) {
                    return;
                }
                $load = $plan->load;
                $allowance = $this->confirmedFreight($brief, $plan);
                $selected = [];
                if ($allowance !== null && Bid::whereKey($plan->bid_id)->exists()) {
                    foreach (Lot::managed()->where('payload_bid_id', $plan->bid_id)->whereIn('id', $load['lots'])
                        ->where('state', Lot::CLAIMED)->whereNull('want')->orderBy('id')->get() as $lot) {
                        $weight = PayloadCapacity::weight($lot->lb, $lot->kg, $load['factor']);
                        if ($weight > 0 && $weight <= $allowance) {
                            $allowance -= $weight;
                            $selected[] = $lot->id;
                        }
                    }
                }
                if ($selected !== $load['lots']) {
                    self::notice('SimBrief returned a different load or aircraft. Only whole shipments supported by the returned OFP were retained.');
                }
                $load['lots'] = $selected;
                $plan->update(['state' => $selected ? PayloadPlan::CONFIRMED : PayloadPlan::DECLINED, 'load' => $load]);
            });
        } catch (Throwable $e) {
            self::notice('The saved OFP could not be reconciled ('.class_basename($e).').');
        }
    }

    public function replanning(SimBrief $brief): void
    {
        try {
            PayloadPlan::where('ofp_id', $brief->id)->where('state', PayloadPlan::CONFIRMED)->whereNull('pirep_id')
                ->update(['state' => PayloadPlan::REPLANNING]);
        } catch (Throwable $e) {
            self::notice('The old freight reservation could not be kept for SimBrief regeneration.');
        }
    }

    public function noteUnplannedReport(Pirep $report): void
    {
        if (!$this->settings->on('claim') || $this->settings->payloadPolicy() === Settings::LEGACY || !$report->flight_id) {
            return;
        }
        try {
            $bid = Bid::where('user_id', $report->user_id)->where('flight_id', $report->flight_id)->first();
            if ($bid && $this->freight->carries($bid->flight?->flight_type)
                && !PayloadPlan::whereKey($bid->id)->where('state', PayloadPlan::CONFIRMED)->where('aircraft_id', $report->aircraft_id)->exists()) {
                self::notice('A booked flight opened without a reconciled SimBrief load for the reported aircraft.');
            }
        } catch (Throwable $e) {
            self::notice('The SimBrief load could not be checked when a booked flight opened.');
        }
    }

    private function confirmedFreight(SimBrief $brief, PayloadPlan $plan): ?float
    {
        $load = $plan->load;
        $xml = $brief->xml;
        if (!$xml || (int) $brief->user_id !== (int) $plan->user_id || $brief->flight_id !== $plan->flight_id
            || (int) $brief->aircraft_id !== (int) $plan->aircraft_id
            || (string) $xml->origin->icao_code !== $load['origin'] || (string) $xml->destination->icao_code !== $load['destination']
            || PayloadCapacity::factor((string) $xml->params->units) !== (float) $load['factor']
            || strcasecmp((string) $xml->aircraft->reg, $load['registration']) !== 0
            || (string) $xml->api_params->type !== $load['type']) {
            return null;
        }
        $weights = $xml->weights;
        $cargo = PayloadCapacity::nonnegative((string) $weights->cargo);
        $payload = PayloadCapacity::nonnegative((string) $weights->payload);
        $zfw = PayloadCapacity::positive((string) $weights->est_zfw);
        $maxZfw = PayloadCapacity::positive((string) $weights->max_zfw);
        $pax = PayloadCapacity::nonnegative((string) $weights->pax_count);
        if ($cargo === null || $cargo > $load['hold'] || $payload === null || $pax === null
            || $pax > $load['pax'] || ($load['max_payload'] !== null && $payload > $load['max_payload'])
            || $zfw === null || $zfw > min($maxZfw ?? INF, $load['mzfw'] ?? INF)) {
            return null;
        }

        // SimBrief's OFP "cargo" includes bags. Preserve the full baseline before crediting additive freight.
        $bagWeight = PayloadCapacity::nonnegative((string) $weights->bag_weight);
        $bagCount = PayloadCapacity::nonnegative((string) $weights->bag_count_actual) ?? $pax;
        $baggage = max($load['baggage'], ($bagWeight ?? 0) * $bagCount);
        $freight = PayloadCapacity::nonnegative((string) $weights->freight_added);
        if ($freight === null && $pax > 0 && $bagWeight === null) {
            return null;
        }
        $base = $load['policy'] === Settings::ADDITIVE ? $load['base'] : 0;
        if ($load['policy'] === Settings::ADDITIVE
            && PayloadCapacity::nonnegative((string) $xml->api_params->cargo) !== (float) $load['fields']['cargo']) {
            return null;
        }

        return max(0, min($freight ?? INF, $cargo - $baggage) - $base);
    }

    private function dispatched(array $form): bool
    {
        return DB::table('pireps')->where('user_id', $form['user'])->where('flight_id', $form['flight'])->whereNull('deleted_at')
            ->where(function ($query) use ($form) {
                $query->whereIn('state', [PirepState::IN_PROGRESS, PirepState::PAUSED, PirepState::PENDING]);
                if (isset($form['prepared_at'])) {
                    $query->orWhere(fn ($recent) => $recent->where('state', PirepState::ACCEPTED)->where('created_at', '>=', $form['prepared_at']));
                }
            })->exists();
    }

    private static function skip(string $message): array
    {
        self::notice($message);

        return [];
    }

    public static function notice(string $message): void
    {
        try {
            if ((self::lastNotice()['message'] ?? null) !== $message) {
                Log::warning(Meta::LOG_MARK.$message);
            }
            Cache::put(self::NOTICE, ['message' => $message, 'at' => gmdate('Y-m-d H:i:s')], now()->addDays(7));
        } catch (Throwable $ignored) {
            // Diagnostics must never interrupt SimBrief.
        }
    }

    public static function lastNotice(): ?array
    {
        try {
            return Cache::get(self::NOTICE);
        } catch (Throwable $ignored) {
            return null;
        }
    }
}
