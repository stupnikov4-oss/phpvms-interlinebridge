{{--
  Interline Bridge: the page of the pilots, inside the theme of the site.
  $d - Pages::board(): what waits at our gateways and which flights carry it (every gateway folded to one line,
  or the page of one gateway), what this pilot carries, what his bookings carry no more, what he delivered lately,
  what the whole airline carries now and has delivered.
  The order of the page: the pilot's own freight first, then what he can take, then the airline.
  Plain Bootstrap classes that Bootstrap 4 and 5 themes both know, and a few rules of its own (prefix ib-) that read
  well on a light and on a dark theme. Gateways and lists fold with the details element of HTML: no script.
  The checks of the module read this page by the ids, classes and data-attributes below: keep them when the look
  changes. Blade: never put a directive straight after a letter or a digit (it is not compiled then).
--}}
@extends('app')
@section('title', 'Interline freight')

@section('content')
<style>
  #ib-board .ib-lead { max-width: 60rem; }
  #ib-board .ib-muted { opacity: .72; }
  #ib-board .ib-small { font-size: .875em; }
  #ib-board .ib-tag { display: inline-block; padding: .05em .55em; border-radius: 1em; font-size: .78em; font-weight: 600; line-height: 1.6; border: 1px solid rgba(127, 127, 127, .45); white-space: nowrap; }
  #ib-board .ib-tag.ib-good { border-color: rgba(46, 160, 90, .6); background: rgba(46, 160, 90, .14); }
  #ib-board .ib-tag.ib-hand { border-color: rgba(70, 130, 200, .6); background: rgba(70, 130, 200, .12); }
  #ib-board .ib-tag.ib-wait { border-color: rgba(220, 150, 20, .7); background: rgba(220, 150, 20, .15); }
  #ib-board .ib-tag.ib-gone { border-color: rgba(200, 70, 60, .6); background: rgba(200, 70, 60, .12); }
  #ib-board .ib-list { list-style: none; padding: 0; margin: 0; }
  #ib-board .ib-list > li { padding: .65rem 0; border-top: 1px solid rgba(127, 127, 127, .22); }
  #ib-board .ib-list > li:first-child { border-top: 0; padding-top: 0; }
  #ib-board .ib-list > li:last-child { padding-bottom: 0; }
  #ib-board .ib-what { font-weight: 600; }
  #ib-board .ib-lane { padding: .7rem 0; border-top: 1px solid rgba(127, 127, 127, .22); }
  #ib-board .ib-lane:first-child { border-top: 0; padding-top: 0; }
  #ib-board .ib-lane:last-child { padding-bottom: 0; }
  #ib-board .ib-lane > p { margin: 0; }
  #ib-board .ib-flights { margin: .3rem 0 0; }
  #ib-board .ib-flights a { display: inline-block; margin: 0 .35rem .25rem 0; padding: .05em .5em; border: 1px solid rgba(127, 127, 127, .4); border-radius: .3rem; text-decoration: none; }
  #ib-board .ib-flights a[data-booked="1"] { border-color: rgba(46, 160, 90, .7); background: rgba(46, 160, 90, .12); }
  #ib-board .ib-pieces { list-style: none; padding: 0; margin: .4rem 0 0; }
  #ib-board .ib-pieces li { font-size: .9em; padding: .1rem 0; }
  #ib-board .ib-pieces abbr { text-decoration: none; cursor: help; }
  #ib-board .card { margin-bottom: 1rem; }
  #ib-board details > summary { list-style: none; cursor: pointer; }
  #ib-board details > summary::-webkit-details-marker { display: none; }
  #ib-board details > summary::marker { content: ""; }
  #ib-board details:not([open]) > summary.card-header { border-bottom: 0; }
  #ib-board summary:focus-visible { outline: 2px solid rgba(60, 130, 220, .8); outline-offset: -2px; }
  #ib-board .ib-head { display: flex; flex-wrap: wrap; align-items: center; gap: .2rem .6rem; }
  #ib-board .ib-chev { flex: none; width: .5rem; height: .5rem; margin: 0 .25rem 0 .1rem; border-right: 2px solid currentColor; border-bottom: 2px solid currentColor; transform: rotate(-45deg); opacity: .55; transition: transform .15s ease; }
  #ib-board details[open] > summary .ib-chev { transform: rotate(45deg); }
  #ib-board .ib-head .ib-sum { margin-left: auto; }
  #ib-board details.ib-quiet > summary { opacity: .78; }
  #ib-board .ib-row { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: .15rem 1rem; }
  #ib-board .ib-tags { display: inline-flex; flex-wrap: wrap; gap: .25rem; }
  #ib-board .ib-asof { margin: 0 0 .6rem; }
  #ib-board .ib-more { margin: .75rem 0 0; padding-top: .6rem; border-top: 1px dashed rgba(127, 127, 127, .3); }
  #ib-board .ib-note { padding: .55rem .8rem; border: 1px solid rgba(220, 150, 20, .6); border-radius: .4rem; background: rgba(220, 150, 20, .1); }
  #ib-board .ib-pills { margin: 0 0 1rem; }
  #ib-board .ib-pill { display: inline-block; margin: 0 .4rem .4rem 0; padding: .25rem .85rem; border: 1px solid rgba(127, 127, 127, .45); border-radius: 1rem; font-size: .9em; line-height: 1.5; text-decoration: none; }
  #ib-board strong.ib-pill { border-color: rgba(60, 130, 220, .65); background: rgba(60, 130, 220, .16); }
  #ib-board .ib-pilot { white-space: nowrap; }
  @media (max-width: 575.98px) { #ib-board .ib-head .ib-sum { flex-basis: 100%; margin-left: 0; padding-left: 1.1rem; } }
</style>
@php
  $num = fn ($n) => number_format((int) $n);
  $lbkg = fn ($lb, $kg) => number_format((int) $lb).' lb ('.number_format((int) $kg).' kg)';
  $ships = fn ($n) => number_format((int) $n).' '.((int) $n === 1 ? 'shipment' : 'shipments');
  $dests = fn ($n) => (int) $n.' '.((int) $n === 1 ? 'destination' : 'destinations');
  $usTitle = $d['member']['name'] !== '' ? $d['member']['name'] : 'Our airline';
  $usBy = $d['member']['name'] !== '' ? $d['member']['name'] : 'our airline';
  $ownRules = 'Carried by the freight rules of this site itself, not by its Interline Bridge module.';
  $pilotOf = fn ($p) => $p['pilot'] ? trim($p['pilot']['ident'].' '.$p['pilot']['name']) : '';
  $one = $d['gateway'] !== null;
  /* the gateway the pilot stands at comes first; the others keep the order of their codes */
  $gws = $d['gateways'];
  usort($gws, fn ($a, $b) => (int) $b['here'] <=> (int) $a['here']);
@endphp
<div id="ib-board">
  <h2>Interline freight</h2>

  @if(!$d['on'])
    <div class="card"><div class="card-body">
      <p id="ib-off" class="mb-0">Interline freight is not available right now: the connection to the Interline Bridge is switched off.</p>
    </div></div>
  @else
    <p id="ib-intro" class="ib-lead">
      @if($d['member']['code'] !== ''){{ $d['member']['name'] !== '' ? $d['member']['name'] : $d['member']['code'] }} is a member of the Interline Bridge.@endif
      Partner airlines leave freight at our gateways, and we fly it on.
      @if($d['auto'] && !$d['legacy_payload'])Eligible freight is allocated automatically when a booked flight is planned in SimBrief.
      @elseif($d['auto'])Book a flight listed below and the freight waiting for its destination is yours; it is delivered when your report is accepted.
      @elseif(!$d['rules']) Automatic freight allocation is off.@endif
      @if($d['auto'] && $d['hours'] !== null)Fly freight within {{ $d['hours_words'] }} of the {{ $d['legacy_payload'] ? 'booking' : 'claim' }}. After that the Bridge returns it to the waiting list.@endif
    </p>

    @if($d['mine'])
      <div class="card">
        <div class="card-header"><strong>On your flights</strong></div>
        <div class="card-body">
          <ul id="ib-mine" class="ib-list">
            @foreach($d['mine'] as $p)
              <li data-flight="{{ $p['flight_id'] }}" data-confirmed="{{ $p['confirmed'] ? 1 : 0 }}">
                <div>
                  <span class="ib-what">{{ $p['what'] }}</span>, {{ $lbkg($p['lb'], $p['kg']) }}, {{ $p['pcs'] }} {{ $p['pcs'] === 1 ? 'piece' : 'pieces' }}{{ $p['from'] !== '' ? ', from '.$p['from'] : '' }}
                </div>
                <div class="ib-small">
                  {{ $p['at'] }} to {{ $p['to'] }} {{ $p['to_city'] }}@if($p['flight'] !== ''), on <a href="{{ url('/flights/'.$p['flight_id']) }}">{{ $p['flight'] }}</a>@endif
                  @if(!$p['confirmed'])
                    <span class="ib-tag ib-wait">being claimed</span>
                  @elseif($p['due'])
                    <span class="ib-tag {{ $p['due']['past'] ? 'ib-gone' : 'ib-good' }}">Fly it by {{ $p['due']['at'] }}{{ $p['due']['left'] !== '' ? ' ('.$p['due']['left'].' left)' : '' }}</span>
                  @endif
                </div>
              </li>
            @endforeach
          </ul>
        </div>
      </div>
    @endif

    @if($d['lost'])
      <div class="card">
        <div class="card-header"><strong>No longer on your flights</strong></div>
        <div class="card-body">
          <ul id="ib-lost" class="ib-list">
            @foreach($d['lost'] as $p)
              <li data-why="{{ $p['why'] }}">
                <div><span class="ib-what">{{ $p['what'] }}</span>, {{ $lbkg($p['lb'], $p['kg']) }}, {{ $p['gw'] }} to {{ $p['to'] }}{{ $p['flight'] !== '' ? ', '.$p['flight'] : '' }} <span class="ib-tag ib-gone">{{ $p['word'] }}</span></div>
                <div class="ib-small ib-muted">{{ $p['text'] }}</div>
              </li>
            @endforeach
          </ul>
        </div>
      </div>
    @endif

    @if($d['lately'])
      <details class="card" id="ib-lately-card">
        <summary class="card-header ib-head">
          <span class="ib-chev" aria-hidden="true"></span>
          <strong>Your last deliveries</strong>
          <span class="ib-sum ib-muted">{{ count($d['lately']) }}</span>
        </summary>
        <div class="card-body">
          <ul id="ib-lately" class="ib-list">
            @foreach($d['lately'] as $p)
              <li>
                <span class="ib-what">{{ $p['what'] }}</span>, {{ $lbkg($p['lb'], $p['kg']) }}, {{ $p['gw'] }} to {{ $p['to'] }} {{ $p['to_city'] }}{{ $p['from'] !== '' ? ', for '.$p['from'] : '' }}
                @if($p['at'])<span class="ib-small ib-muted">- {{ gmdate('D j M, H:i', $p['at']) }} UTC</span>@endif
              </li>
            @endforeach
          </ul>
        </div>
      </details>
    @endif

    @if($one)
      <p id="ib-back" class="ib-small mt-4 mb-1"><a href="{{ route('interlinebridge.index') }}">&larr; All gateways{{ $d['gateways_n'] > 1 ? ' ('.$d['gateways_n'].')' : '' }}</a></p>
      <h4>Waiting at {{ $d['gateway'] }} {{ $gws[0]['gw_city'] ?? '' }}</h4>
    @else
      <h4 class="mt-4">Waiting at our gateways</h4>
    @endif
    @if($d['unknown'] !== '')
      <p id="ib-unknown" class="ib-note">{{ $d['unknown'] }} is not one of our gateways now. Our gateways are listed below.</p>
    @endif
    @if(!$one && count($gws) > 1)
      <p class="ib-small ib-muted">Open a gateway to see where its freight goes and which flights take it there.</p>
    @endif
    @if($one && $gws)
      @php $here = route('interlinebridge.gateway', ['gw' => $d['gateway']]); @endphp
      <p id="ib-filter" class="ib-pills" data-all="{{ $d['all'] ? 1 : 0 }}">
        @if($d['all'])
          <a class="ib-pill" href="{{ $here }}">Only destinations with freight waiting ({{ $gws[0]['lanes_waiting'] }})</a><strong class="ib-pill">All destinations ({{ $gws[0]['lanes_n'] }})</strong>
        @else
          <strong class="ib-pill">Only destinations with freight waiting ({{ $gws[0]['lanes_waiting'] }})</strong><a class="ib-pill" href="{{ $here }}?all=1">All destinations ({{ $gws[0]['lanes_n'] }})</a>
        @endif
      </p>
    @endif
    @if($d['network'] > 0 && !$gws)
      <div class="card"><div class="card-body">
        <p id="ib-no-flights" class="mb-0">No flight of ours goes from a gateway to the airports beyond it yet.</p>
      </div></div>
    @endif
    <div id="ib-gateways" data-gateway="{{ $d['gateway'] ?? '' }}" data-all="{{ $d['all'] ? 1 : 0 }}">
    @forelse($gws as $g)
      @php
        $own = route('interlinebridge.gateway', ['gw' => $g['gw']]);
        $rest = $g['lanes_n'] - count($g['lanes']);
      @endphp
      <details class="card ib-gateway-card{{ $g['sum']['n'] > 0 ? '' : ' ib-quiet' }}" data-gw="{{ $g['gw'] }}" data-open="{{ $g['open'] ? 1 : 0 }}" data-here="{{ $g['here'] ? 1 : 0 }}" data-n="{{ $g['sum']['n'] }}" data-lanes="{{ $g['lanes_n'] }}" data-waiting="{{ $g['lanes_waiting'] }}" @if($g['open']) open @endif>
        <summary class="card-header ib-head">
          <span class="ib-chev" aria-hidden="true"></span>
          <span><strong>{{ $g['gw'] }}</strong> {{ $g['gw_city'] }}</span>
          @if($g['here'])<span class="ib-tag ib-good">you are here</span>@endif
          <span class="ib-sum">
            @if($g['sum']['n'] > 0)
              {{ $ships($g['sum']['n']) }}, {{ $lbkg($g['sum']['lb'], $g['sum']['kg']) }}
              <span class="ib-muted">for {{ $g['lanes_waiting'] === $g['lanes_n'] ? ($g['lanes_n'] === 1 ? '1 destination' : 'all '.$g['lanes_n'].' destinations') : $g['lanes_waiting'].' of '.$dests($g['lanes_n']) }}</span>
            @elseif($g['lanes_n'] > 0)
              <span class="ib-muted">{{ $g['as_of'] ? 'Nothing waiting' : 'Not read yet' }}, {{ $dests($g['lanes_n']) }}</span>
            @else
              <span class="ib-muted">No flight to book from here yet</span>
            @endif
          </span>
        </summary>
        <div class="card-body">
          @if($g['as_of'] || $g['lanes_n'] > 0)
          <p class="ib-asof ib-small ib-muted">
            @if($g['as_of'])
              As of {{ gmdate('D j M, H:i', $g['as_of']) }} UTC.
            @else
              Not read from the Bridge yet: the site reads what waits at the gateways every hour.
            @endif
          </p>
          @endif
          <div class="ib-gateway" data-gw="{{ $g['gw'] }}">
            @foreach($g['lanes'] as $l)
              <div class="ib-lane" data-to="{{ $l['to'] }}" data-n="{{ $l['sum']['n'] }}">
                <p class="ib-row">
                  <span><strong>To {{ $l['to'] }}</strong> {{ $l['to_city'] }}</span>
                  @if($l['sum']['n'] > 0)
                    <span>{{ $ships($l['sum']['n']) }}, {{ $lbkg($l['sum']['lb'], $l['sum']['kg']) }}</span>
                  @else
                    <span class="ib-muted">{{ $g['as_of'] ? 'nothing waiting' : 'not read yet' }}</span>
                  @endif
                </p>
                <div class="ib-flights ib-small">
                  <span class="ib-muted">Flights:</span>
                  @foreach($l['flights'] as $f)
                    <a href="{{ url('/flights/'.$f['id']) }}" data-flight="{{ $f['id'] }}" data-booked="{{ $f['booked'] ? 1 : 0 }}" title="{{ $f['booked'] ? 'You have booked this flight' : 'Open the flight' }}">{{ $f['ident'] }}{{ $f['booked'] ? ' (booked)' : '' }}</a>
                  @endforeach
                  @if($l['more_flights'] > 0)<span class="ib-muted">and {{ $l['more_flights'] }} more</span>@endif
                </div>
                @if($l['pieces'])
                  <ul class="ib-pieces">
                    @foreach($l['pieces'] as $p)
                      <li>{{ $p['what'] }}, {{ number_format($p['lb']) }} lb ({{ number_format($p['kg']) }} kg), {{ $p['pcs'] }} {{ $p['pcs'] === 1 ? 'piece' : 'pieces' }}{{ $p['from'] !== '' ? ', from '.$p['from'] : '' }}
                        @foreach($p['shc'] as $c)<abbr class="ib-tag" title="{{ $c[1] }}">{{ $c[0] }}</abbr> @endforeach</li>
                    @endforeach
                  </ul>
                @endif
              </div>
            @endforeach
          </div>
          @if(!$g['lanes'] && ($g['as_of'] || $g['lanes_n'] === 0))
            <p class="ib-none ib-muted mb-0">@if($g['lanes_n'] === 0)No flight of ours goes from {{ $g['gw'] }} to the airports beyond it yet.@else Nothing is waiting at {{ $g['gw'] }} right now.@endif</p>
          @endif
          @if(!$one)
            <p class="ib-more ib-small">
              <a class="ib-gw-link" href="{{ $own }}">Open the page of {{ $g['gw'] }}</a>@if($rest > 0)<span class="ib-muted"> | </span><a class="ib-gw-all" href="{{ $own }}?all=1">{{ $g['lanes_n'] === 1 ? 'Show its destination' : 'Show all '.$g['lanes_n'].' destinations' }}</a>@endif
            </p>
          @endif
        </div>
      </details>
    @empty
      @if($d['network'] === 0)
        <div class="card"><div class="card-body">
          <p id="ib-no-network" class="mb-0">Our network has not been read from the Bridge yet.</p>
        </div></div>
      @endif
    @endforelse
    </div>

    @if($d['claimed'])
      <details class="card mt-4" id="ib-claimed-card" open>
        <summary class="card-header ib-head">
          <span class="ib-chev" aria-hidden="true"></span>
          <strong>{{ $usTitle }} carries now</strong>
          <span id="ib-claimed-sum" class="ib-sum" data-n="{{ $d['claimed_sum']['n'] }}">{{ $ships($d['claimed_sum']['n']) }}, {{ $lbkg($d['claimed_sum']['lb'], $d['claimed_sum']['kg']) }}</span>
        </summary>
        <div class="card-body">
          <ul id="ib-claimed" class="ib-list" data-names="{{ $d['names'] ? 1 : 0 }}">
            @foreach($d['claimed'] as $p)
              <li data-flight="{{ $p['flight_id'] }}" data-confirmed="{{ $p['confirmed'] ? 1 : 0 }}" data-mine="{{ $p['mine'] ? 1 : 0 }}" data-hand="{{ $p['hand'] ? 1 : 0 }}">
                <div class="ib-row">
                  <span><span class="ib-what">{{ $p['what'] }}</span>, {{ $lbkg($p['lb'], $p['kg']) }}, {{ $p['pcs'] }} {{ $p['pcs'] === 1 ? 'piece' : 'pieces' }}{{ $p['from'] !== '' ? ', from '.$p['from'] : '' }}</span>
                  <span class="ib-tags">
                    @if($p['mine'])<span class="ib-tag ib-good">yours</span>@endif
                    @if($p['hand'])<span class="ib-tag ib-hand" title="{{ $p['taken'] !== '' ? $ownRules : 'Claimed on the Bridge itself (by hand on its page, or by the Bridge), not through this site. The Bridge counts it as ours; this site does not deliver it or give it back.' }}">{{ $p['taken'] !== '' ? $p['taken'] : 'claimed on the Bridge' }}</span>@endif
                    @if($p['arrived'])
                      <span class="ib-tag ib-good" title="The report brought it to its destination; the Bridge is being told.">arrived</span>
                    @elseif($p['leaving'])
                      <span class="ib-tag ib-wait" title="The booking was removed: the piece goes back to the waiting list of the Bridge.">going back to the Bridge</span>
                    @elseif(!$p['confirmed'])
                      <span class="ib-tag ib-wait">being claimed</span>
                    @elseif($p['due'])
                      <span class="ib-tag {{ $p['due']['past'] ? 'ib-gone' : 'ib-good' }}">Fly it by {{ $p['due']['at'] }}{{ $p['due']['left'] !== '' ? ' ('.$p['due']['left'].' left)' : '' }}</span>
                    @endif
                  </span>
                </div>
                <div class="ib-small">{{ $p['at'] }} to {{ $p['to'] }} {{ $p['to_city'] }}@if($p['flight'] !== '' && $p['flight_id'] === ''), on {{ $p['flight'] }}@elseif($p['flight'] !== ''), on <a href="{{ url('/flights/'.$p['flight_id']) }}">{{ $p['flight'] }}</a>@endif<wbr>@if($p['pilot']), <span class="ib-pilot">pilot {{ $pilotOf($p) }}</span>@endif</div>
              </li>
            @endforeach
          </ul>
          @if($d['claimed_more'] > 0)<p id="ib-claimed-more" class="ib-small ib-muted mt-2 mb-0">and {{ $d['claimed_more'] }} more</p>@endif
        </div>
      </details>
    @endif

    @if($d['delivered'])
      <details class="card" id="ib-delivered-card">
        <summary class="card-header ib-head">
          <span class="ib-chev" aria-hidden="true"></span>
          <strong>Delivered by {{ $usBy }}</strong>
          <span id="ib-delivered-sum" class="ib-sum" data-n="{{ $d['delivered_sum']['all']['n'] }}" data-recent="{{ $d['delivered_sum']['recent']['n'] }}">{{ $ships($d['delivered_sum']['all']['n']) }}, {{ $lbkg($d['delivered_sum']['all']['lb'], $d['delivered_sum']['all']['kg']) }} <span class="ib-muted">- {{ $num($d['delivered_sum']['recent']['n']) }} in the last {{ $d['delivered_sum']['days'] }} days</span></span>
        </summary>
        <div class="card-body">
          @if(count($d['delivered']) < $d['delivered_sum']['all']['n'])
            <p class="ib-small ib-muted">The last {{ count($d['delivered']) }}, newest first.</p>
          @endif
          <ul id="ib-delivered" class="ib-list" data-names="{{ $d['names'] ? 1 : 0 }}">
            @foreach($d['delivered'] as $p)
              <li data-mine="{{ $p['mine'] ? 1 : 0 }}" data-hand="{{ $p['hand'] ? 1 : 0 }}">
                <div class="ib-row">
                  <span><span class="ib-what">{{ $p['what'] }}</span>, {{ $lbkg($p['lb'], $p['kg']) }}{{ $p['from'] !== '' ? ', for '.$p['from'] : '' }}</span>
                  <span class="ib-tags">
                    @if($p['mine'])<span class="ib-tag ib-good">yours</span>@endif
                    @if($p['hand'])<span class="ib-tag ib-hand" title="{{ $p['taken'] !== '' ? $ownRules : 'Delivered on the Bridge itself (by hand on its page, or by the Bridge from a flight report), not through this site.' }}">{{ $p['taken'] !== '' ? $p['taken'] : 'delivered on the Bridge' }}</span>@endif
                    @if($p['at'])<span class="ib-small ib-muted">{{ gmdate('D j M, H:i', $p['at']) }} UTC</span>@endif
                  </span>
                </div>
                <div class="ib-small">{{ $p['gw'] }} to {{ $p['to'] }} {{ $p['to_city'] }}{{ $p['flight'] !== '' ? ', '.$p['flight'] : '' }}@if($p['pilot']), <span class="ib-pilot">pilot {{ $pilotOf($p) }}</span>@endif</div>
              </li>
            @endforeach
          </ul>
        </div>
      </details>
    @endif
  @endif
</div>
@endsection
