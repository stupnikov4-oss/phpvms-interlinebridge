{{--
  Interline Bridge: the page of the pilots, inside the theme of the site.
  $d - Pages::board(): what waits at our gateways and which flights carry it, what this pilot carries, what his
  bookings carry no more, what he delivered lately.
  Plain Bootstrap classes that Bootstrap 4 and 5 themes both know, and a few rules of its own (prefix ib-) that read
  well on a light and on a dark theme. The checks of the module read this page by the ids, classes and data-
  attributes below: keep them when the look changes.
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
</style>
@php
  $num = fn ($n) => number_format((int) $n);
  $lbkg = fn ($lb, $kg) => number_format((int) $lb).' lb ('.number_format((int) $kg).' kg)';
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
      @if($d['auto'])Book a flight listed below and the freight waiting for its destination is yours; it is delivered when your report is accepted.@else Freight is not taken at a booking right now.@endif
      @if($d['hours'] !== null)Fly it within {{ $d['hours_words'] }} of the booking: after that the Bridge gives it back to its waiting list.@endif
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

    @php
      /* a pilot sees the routes he can book: a route without a flight to book is the administrator's business
         (the health check on the administrator's page names it) */
      $shown = [];
      foreach ($d['gateways'] as $g) {
          $g['lanes'] = array_values(array_filter($g['lanes'], fn ($l) => !empty($l['flights'])));
          if ($g['lanes']) {
              $shown[] = $g;
          }
      }
    @endphp
    <h4 class="mt-4">Waiting at our gateways</h4>
    @if($d['gateways'] && !$shown)
      <div class="card"><div class="card-body">
        <p id="ib-no-flights" class="mb-0">No flight of ours goes from a gateway to the airports beyond it yet.</p>
      </div></div>
    @endif
    @forelse($shown as $g)
      <div class="card ib-gateway-card">
        <div class="card-header">
          <strong>{{ $g['gw'] }}</strong> {{ $g['gw_city'] }}
          <span class="ib-small ib-muted">- @if($g['as_of'])as of {{ gmdate('D j M, H:i', $g['as_of']) }} UTC @else not read yet @endif</span>
        </div>
        <div class="card-body">
          <div class="ib-gateway" data-gw="{{ $g['gw'] }}">
            @foreach($g['lanes'] as $l)
              <div class="ib-lane" data-to="{{ $l['to'] }}" data-n="{{ $l['sum']['n'] }}">
                <p>
                  <strong>To {{ $l['to'] }}</strong> {{ $l['to_city'] }}:
                  @if($l['sum']['n'] > 0)
                    {{ $l['sum']['n'] }} {{ $l['sum']['n'] === 1 ? 'shipment' : 'shipments' }}, {{ $lbkg($l['sum']['lb'], $l['sum']['kg']) }}
                  @else
                    <span class="ib-muted">nothing waiting</span>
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
        </div>
      </div>
    @empty
      @if(!$d['gateways'])
        <div class="card"><div class="card-body">
          <p id="ib-no-network" class="mb-0">Our network has not been read from the Bridge yet.</p>
        </div></div>
      @endif
    @endforelse

    @if($d['lately'])
      <div class="card">
        <div class="card-header"><strong>You delivered</strong></div>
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
      </div>
    @endif
  @endif
</div>
@endsection
