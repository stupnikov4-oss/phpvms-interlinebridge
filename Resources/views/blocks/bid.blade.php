{{--
  A block for one flight in the list of flights or bookings of a theme:
  @includeIf('interlinebridge::blocks.bid', ['flight' => $flight])
  $ib - Pages::onBid() for the pilot who is signed in, or null: then nothing at all is printed - a flight that
  carries no partner freight of his shows nothing.
  One short line; its look is written into the tags themselves, so that a long list does not repeat a style sheet.

  Drawn inside try / catch, like the flight block (see blocks/flight.blade.php): whatever goes wrong here, the
  page of the theme opens without the block. The checks of the module read the block by its first tag and its
  data- attributes: keep them.
--}}
@if(is_array($ibSummary ?? null))
<span class="ib-summary" style="display: inline-block; margin: 0 .4rem .35rem 0; padding: .1em .65em; border-radius: 1em; font-size: .85em; border: 1px solid rgba(127, 127, 127, .45);">Interline freight reserved: {{ number_format($ibSummary['lb']) }} lb ({{ number_format($ibSummary['kg']) }} kg)@php $due = \Modules\InterlineBridge\Services\Pages::due($ibSummary['fly_by']); @endphp
  @if($due)
    <br>{{ $ibSummary['deadline_missing'] ? 'Earliest known fly-by deadline:' : 'Fly by:' }} <time datetime="{{ $due['iso'] }}">{{ $due['at'] }}</time>
  @endif
</span>
@elseif(is_array($ib ?? null))
@php
  $__ibLevel = ob_get_level();
  $__ibLoops = count($__env->getLoopStack());
  ob_start();
  try {
@endphp
<span class="ib-bid" data-n="{{ $ib['n'] }}" data-lost="{{ $ib['lost'] }}">
  @if($ib['n'] > 0)
    @php $due = $ib['fly_by'] !== null ? \Modules\InterlineBridge\Services\Pages::due($ib['fly_by']) : null; @endphp
    <span style="display: inline-block; margin: 0 .4rem .35rem 0; padding: .1em .65em; border-radius: 1em; font-size: .85em; border: 1px solid rgba(46, 160, 90, .6); background: rgba(46, 160, 90, .12);">Interline freight: {{ number_format($ib['lb']) }} lb ({{ number_format($ib['kg']) }} kg){{ $ib['confirmed'] ? '' : ', being claimed' }}{{ $due ? ', fly it by '.$due['at'] : '' }}</span>
  @endif
  @if($ib['lost'] > 0)
    <span style="display: inline-block; margin: 0 .4rem .35rem 0; padding: .1em .65em; border-radius: 1em; font-size: .85em; border: 1px solid rgba(200, 70, 60, .6); background: rgba(200, 70, 60, .12);">{{ $ib['lost'] }} Interline {{ $ib['lost'] === 1 ? 'shipment is' : 'shipments are' }} no longer on this flight</span>
  @endif
</span>
@php
      echo ob_get_clean();
  } catch (\Throwable $__ibError) {
      while (ob_get_level() > $__ibLevel) {
          ob_end_clean();
      }
      while (count($__env->getLoopStack()) > $__ibLoops) {
          $__env->popLoop();
      }
      try {
          \Illuminate\Support\Facades\Log::warning(\Modules\InterlineBridge\Support\Meta::LOG_MARK.'the booking block could not be drawn: '.class_basename($__ibError));
      } catch (\Throwable $__ibIgnored) {
          /* no log - the page opens all the same */
      }
  }
@endphp
@endif
