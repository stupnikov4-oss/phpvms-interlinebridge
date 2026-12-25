{{--
  A block for the flight page of a theme: @includeIf('interlinebridge::blocks.flight', ['flight' => $flight])
  $ib - Pages::forFlight() for the pilot who is signed in, or null: then nothing at all is printed.
  The block is a Bootstrap card (Bootstrap 4 and 5 themes both know it) with a few rules of its own (prefix ib-)
  that read well on a light and on a dark theme.

  THE BLOCK LIVES INSIDE A PAGE OF THE THEME: whatever goes wrong while it is drawn, that page must open. So the
  whole block is drawn inside try / catch (the two blocks of PHP): on a failure what was printed so far is
  dropped, the loops the block had opened are closed, one line goes to the log of the site - and the page goes on
  without the block. Keep everything of the block between the two blocks of PHP, and include no other view from
  here: a view that fails inside an include takes the sections of the whole page with it. (And never write the
  name of a Blade directive with its at-sign inside a comment: Blade reads the PHP blocks before the comments.)
  The checks of the module read the block by its first tag and its data- attributes: keep them.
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
<div class="ib-flight" data-booked="{{ $ib['booked'] ? 1 : 0 }}" data-n="{{ $ib['sum']['n'] }}">
<style>
  .ib-flight .ib-card { margin-bottom: 1rem; }
  .ib-flight .ib-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .25rem .75rem; margin-bottom: .35rem; }
  .ib-flight .ib-title { font-weight: 600; }
  .ib-flight .ib-tag { display: inline-block; padding: .05em .55em; border-radius: 1em; font-size: .8em; font-weight: 600; line-height: 1.6; border: 1px solid rgba(127, 127, 127, .45); white-space: nowrap; }
  .ib-flight .ib-tag.ib-good { border-color: rgba(46, 160, 90, .6); background: rgba(46, 160, 90, .14); }
  .ib-flight .ib-tag.ib-wait { border-color: rgba(220, 150, 20, .7); background: rgba(220, 150, 20, .15); }
  .ib-flight .ib-tag.ib-gone { border-color: rgba(200, 70, 60, .6); background: rgba(200, 70, 60, .12); }
  .ib-flight .ib-line { margin: 0 0 .35rem; }
  .ib-flight .ib-pieces { list-style: none; padding: 0; margin: .25rem 0 .35rem; }
  .ib-flight .ib-pieces li { padding: .15rem 0; font-size: .92em; }
  .ib-flight .ib-lost { margin: .45rem 0 .2rem; padding-top: .45rem; border-top: 1px solid rgba(127, 127, 127, .22); font-size: .92em; }
  .ib-flight .ib-muted { opacity: .72; }
  .ib-flight .ib-more { font-size: .85em; }
  .ib-flight .ib-big { margin: .45rem 0 .2rem; padding-top: .45rem; border-top: 1px solid rgba(127, 127, 127, .22); font-size: .92em; }
</style>
<div class="card ib-card">
  <div class="card-body">
    @php $__ibSure = count(array_filter(array_column($ib['pieces'], 'confirmed'))); @endphp
    <div class="ib-head">
      <span class="ib-title">Interline freight</span>
      @if($ib['pieces'] && $__ibSure > 0)
        <span class="ib-tag ib-good">on board</span>
      @elseif($ib['pieces'])
        <span class="ib-tag ib-wait">being claimed</span>
      @elseif($ib['served'] && !$ib['booked'])
        <span class="ib-tag">gateway flight</span>
      @endif
    </div>
    @if($ib['pieces'])
      <p class="ib-line">{{ $ib['sum']['n'] }} {{ $ib['sum']['n'] === 1 ? 'shipment' : 'shipments' }}, {{ number_format($ib['sum']['lb']) }} lb ({{ number_format($ib['sum']['kg']) }} kg) for {{ $ib['arr'] }} {{ $ib['arr_city'] }}.</p>
      @if($ib['fly_by'] !== null)
        @php $due = \Modules\InterlineBridge\Services\Pages::due($ib['fly_by']); @endphp
        <p class="ib-line"><span class="ib-tag {{ $due['past'] ? 'ib-gone' : 'ib-wait' }}">Fly it by {{ $due['at'] }}{{ $due['left'] !== '' ? ' ('.$due['left'].' left)' : '' }}</span>@if($due['past']) The give-back time has passed: the Bridge may take it back at any moment.@endif</p>
      @endif
      <ul class="ib-pieces">
        @foreach($ib['pieces'] as $p)
          <li data-confirmed="{{ $p['confirmed'] ? 1 : 0 }}">{{ $p['what'] }}, {{ number_format($p['lb']) }} lb, {{ $p['pcs'] }} {{ $p['pcs'] === 1 ? 'piece' : 'pieces' }}{{ $p['from'] !== '' ? ', from '.$p['from'] : '' }}@if(!$p['confirmed'] && $__ibSure > 0) <span class="ib-tag ib-wait">being claimed</span>@endif</li>
        @endforeach
      </ul>
      <p class="ib-line ib-muted ib-more">@if($__ibSure === 0)The Bridge has not confirmed the claim yet; the site asks again by itself. @endif It is delivered on the Bridge when your report is accepted.</p>
    @elseif($ib['served'] && !$ib['booked'])
      <p class="ib-line">Partner freight for {{ $ib['arr'] }} {{ $ib['arr_city'] }} may be waiting at {{ $ib['gw'] }}: book this flight and it is yours.@if($ib['hours'] !== null) Fly it within {{ \Modules\InterlineBridge\Services\Pages::hoursWord($ib['hours']) }} of the booking.@endif</p>
      <p class="ib-line ib-more"><a href="{{ url('/interlinebridge') }}">See what waits at our gateways</a></p>
    @elseif($ib['served'])
      <p class="ib-line">Nothing is waiting at {{ $ib['gw'] }} for {{ $ib['arr'] }} right now. Freight left there for {{ $ib['arr'] }} before you fly is taken for this booking.</p>
    @endif
    @if(!empty($ib['too_big']))
      @php
        $__ibRoom = $ib['room'];
        $__ibWhose = ['booking' => 'the cargo hold of the aircraft you booked it with', 'plan' => 'the cargo hold of the aircraft of your SimBrief plan'][$__ibRoom['by']] ?? 'the smallest cargo hold among the aircraft that may fly it';
      @endphp
      <div class="ib-big" data-n="{{ count($ib['too_big']) }}" data-room="{{ $__ibRoom['room_kg'] }}" data-by="{{ $__ibRoom['by'] }}">
        <p class="ib-line">Waiting at {{ $ib['gw'] }} for {{ $ib['arr'] }}, but more than this flight takes:</p>
        <ul class="ib-pieces">
          @foreach($ib['too_big'] as $p)
            <li>{{ $p['what'] }}, {{ number_format($p['lb']) }} lb ({{ number_format($p['kg']) }} kg), {{ $p['pcs'] }} {{ $p['pcs'] === 1 ? 'piece' : 'pieces' }}{{ $p['from'] !== '' ? ', from '.$p['from'] : '' }}</li>
          @endforeach
        </ul>
        <p class="ib-line ib-muted ib-more">This flight takes {{ $__ibRoom['held_kg'] > 0 ? 'up to '.number_format($__ibRoom['room_lb']).' lb ('.number_format($__ibRoom['room_kg']).' kg) more' : 'up to '.number_format($__ibRoom['room_lb']).' lb ('.number_format($__ibRoom['room_kg']).' kg)' }} of partner freight: {{ $__ibRoom['share'] }} % of {{ $__ibWhose }}, {{ number_format($__ibRoom['cap_lb']) }} lb ({{ number_format($__ibRoom['cap_kg']) }} kg). Your airline sets the share.@if($__ibRoom['by'] === 'smallest') Choose your aircraft when you book, or plan the flight with SimBrief, and the site counts that aircraft's hold.@endif</p>
      </div>
    @elseif(is_array($ib['room'] ?? null) && $ib['room']['cap_kg'] === null && !$ib['pieces'])
      <p class="ib-line ib-muted ib-more ib-nohold">No cargo hold is written down for the aircraft of this flight, so it takes no partner freight. The administrator can give their subfleets a cargo capacity or a cargo fare.</p>
    @endif
    @foreach($ib['lost'] as $p)
      <div class="ib-lost" data-why="{{ $p['why'] }}">{{ $p['what'] }}, {{ number_format($p['lb']) }} lb: <span class="ib-tag ib-gone">{{ $p['word'] }}</span> {{ $p['text'] }}</div>
    @endforeach
    @if($ib['again'])
      <p class="ib-line ib-more">To take it again, remove your booking of this flight and book it again.</p>
    @endif
  </div>
</div>
</div>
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
          \Illuminate\Support\Facades\Log::warning(\Modules\InterlineBridge\Support\Meta::LOG_MARK.'the flight block could not be drawn: '.class_basename($__ibError));
      } catch (\Throwable $__ibIgnored) {
          /* no log - the page opens all the same */
      }
  }
@endphp
@endif
