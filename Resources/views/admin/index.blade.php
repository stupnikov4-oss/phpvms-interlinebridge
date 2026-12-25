{{--
  Interline Bridge: the page of the administrator, inside the admin panel of phpVMS.
  $d - Pages::admin(); $message - [ok|bad, text] of the last action, or null.
  Every action is a POST with the CSRF token. The API key is typed into a password field and is never shown again.
  The checks of the module read this page by the ids and data- attributes below: keep them when the look changes.
--}}
@extends('admin.app')
@section('title', 'Interline Bridge')

@section('actions')
  <li><a href="{{ $d['bridge_url'] }}" target="_blank" rel="noopener"><i class="ti-new-window"></i>Open the Bridge</a></li>
  <li><a href="{{ $d['connection_url'] }}" target="_blank" rel="noopener"><i class="ti-settings"></i>Connection page</a></li>
@endsection

@section('css')
  #ib-admin h5 { margin: 0 0 12px; font-weight: 600; }
  #ib-admin label, #ib-admin .checkbox label, #ib-admin .radio label { text-transform: none; }
  #ib-admin .ib-sub { color: #888; font-size: 12px; font-weight: normal; margin-left: 6px; }
  #ib-admin .ib-note { color: #777; font-size: 12px; margin: 4px 0 0; }
  #ib-admin .ib-health { list-style: none; padding: 0; margin: 0 0 4px; }
  #ib-admin .ib-health li { border-left: 4px solid #9a9a9a; background: #f6f6f7; border-radius: 3px; padding: 8px 12px; margin-bottom: 6px; }
  #ib-admin .ib-health li[data-level="ok"] { border-color: #3c9a5f; background: #eef8f1; }
  #ib-admin .ib-health li[data-level="info"] { border-color: #3a87ad; background: #eef5fa; }
  #ib-admin .ib-health li[data-level="warn"] { border-color: #d9a21b; background: #fdf6e3; }
  #ib-admin .ib-health li[data-level="error"] { border-color: #d9534f; background: #fbeceb; }
  #ib-admin .ib-health .ib-fix { display: block; color: #666; font-size: 12px; margin-top: 2px; }
  #ib-admin .ib-facts td { padding: 6px 8px; vertical-align: top; border-top: 1px solid #eee; }
  #ib-admin .ib-facts tr:first-child td { border-top: 0; }
  #ib-admin .ib-facts td:first-child { color: #777; width: 44%; }
  #ib-admin .ib-pill { display: inline-block; padding: 1px 9px; border-radius: 10px; font-size: 12px; font-weight: 600; background: #eee; color: #555; }
  #ib-admin .ib-pill.ib-on { background: #dcf1e3; color: #1f6b3a; }
  #ib-admin .ib-pill.ib-warn { background: #fbeccb; color: #7a5600; }
  #ib-admin .ib-pill.ib-bad { background: #f8dcdb; color: #8a2a27; }
  #ib-admin .ib-buttons form { display: inline-block; margin: 0 6px 6px 0; }
  #ib-admin .ib-switch { margin-bottom: 14px; }
  #ib-admin .ib-switch label { font-weight: 600; }
  #ib-admin .ib-switch .ib-note { margin-left: 20px; }
  #ib-admin .ib-airlines label { display: inline-block; min-width: 46%; font-weight: normal; margin: 2px 0; }
  #ib-admin .ib-share { width: 80px; display: inline-block; }
  #ib-admin .ib-slider { display: block; width: 100%; max-width: 360px; margin: .5rem 0 .25rem; }
  #ib-admin .ib-net td { padding: 8px; vertical-align: top; border-top: 1px solid #eee; }
  #ib-admin .ib-net tr:first-child td { border-top: 0; }
  #ib-admin .ib-net td:first-child { width: 30%; font-weight: 600; }
  #ib-admin .ib-airport { display: inline-block; margin: 2px 6px 4px 0; padding: 2px 8px; border: 1px solid #ddd; border-radius: 3px; background: #fafafa; }
  #ib-admin .ib-airport[data-flight="0"], #ib-admin .ib-airport[data-hold="0"] { border-color: #e2b23d; background: #fdf6e3; }
  #ib-admin .ib-airport em { color: #8a6d1d; font-style: normal; font-size: 12px; }
  #ib-admin .ib-lots { list-style: none; padding: 0; margin: 0; }
  #ib-admin .ib-lots li { display: inline-block; margin: 0 8px 6px 0; padding: 4px 10px; background: #f6f6f7; border-radius: 3px; }
  #ib-admin .ib-lots li strong { margin-right: 4px; }
  #ib-admin .ib-danger-zone { border-top: 1px solid #eee; margin-top: 14px; padding-top: 12px; }
  #ib-admin .ib-box { border-left: 4px solid #d9a21b; background: #fdf6e3; color: #4d3a00; border-radius: 3px; padding: 10px 14px; margin: 0 0 14px; }
@endsection

@section('content')
@php
  $s = $d['status'];
  $base = url('/admin/interlinebridge');
  $when = function ($iso) {
      $t = is_string($iso) && $iso !== '' ? strtotime($iso) : false;

      return $t ? gmdate('D j M Y, H:i', $t).' UTC' : null;
  };
  $onOff = fn ($v) => $v ? 'on' : 'off';
@endphp
<div id="ib-admin">

  @if(is_array($message))
    <div id="ib-flash" class="alert {{ $message[0] === 'ok' ? 'alert-success' : 'alert-danger' }}" data-kind="{{ $message[0] === 'ok' ? 'ok' : 'bad' }}" role="alert"><strong>{{ $message[1] }}</strong></div>
  @endif

  @if($d['copy'])
    <div class="ib-box" role="alert">
      <strong>This is a copy of the site.</strong>
      The API key was stored on {{ $s['bound_to'] ?? 'another address' }}; this site answers at {{ $s['site'] ?? '' }}.
      A copy never talks to the Bridge. If this is the real site at its new address, paste the API key again below.
    </div>
  @endif

  <div class="row">
    <div class="col-md-7">
      <div class="card border-blue-bottom">
        <div class="content">
          <h5>Status <span class="ib-sub">version {{ $d['version'] }}</span></h5>
          <ul id="ib-health" class="ib-health">
            @forelse($d['health'] as $h)
              <li data-level="{{ $h['level'] }}">{{ $h['found'] }}@if($h['fix'] !== '') <span class="ib-fix">{{ $h['fix'] }}.</span>@endif</li>
            @empty
              <li data-level="off">The connection to the Bridge is off: nothing is sent and nothing is read. Switch it on under Settings, or store the API key with "switch the connection on" ticked.</li>
            @endforelse
          </ul>

          <table class="ib-facts" id="ib-facts" style="width: 100%">
            <tr>
              <td>Connection to the Bridge</td>
              <td data-fact="enabled"><span class="ib-pill {{ ($s['enabled'] ?? false) ? 'ib-on' : '' }}">{{ $onOff($s['enabled'] ?? false) }}</span></td>
            </tr>
            <tr>
              <td>Partner freight is taken at a booking</td>
              <td data-fact="claim"><span class="ib-pill {{ ($s['claim'] ?? false) ? 'ib-on' : '' }}">{{ $onOff($s['claim'] ?? false) }}</span></td>
            </tr>
            <tr>
              <td>API key</td>
              <td data-fact="key">@if(($s['key_state'] ?? '') === 'stored')<span class="ib-pill ib-on">stored</span>@elseif(($s['key_state'] ?? '') === 'not a key')<span class="ib-pill ib-bad">the file holds something that is not a key</span>@else<span class="ib-pill">none</span>@endif</td>
            </tr>
            <tr>
              <td>The key belongs to</td>
              <td data-fact="member">@if(($s['member'] ?? null) === null) not asked yet @elseif($s['member'] === '') not said by the Bridge @else {{ $s['member'] }}{{ ($s['member_name'] ?? '') !== '' ? ' - '.$s['member_name'] : '' }} @endif</td>
            </tr>
            <tr>
              <td>This site</td>
              <td data-fact="site">{{ ($s['site'] ?? '') !== '' ? $s['site'] : 'its address is not set (APP_URL)' }}@if($d['copy']) <span class="ib-pill ib-warn">A COPY: the key was stored on {{ $s['bound_to'] }}</span>@endif</td>
            </tr>
            <tr>
              <td>Partner pieces with our pilots</td>
              <td data-fact="held">{{ $d['giveback']['held'] }}@if($d['giveback']['next']) <span class="ib-note">- the first goes back to the Bridge {{ $d['giveback']['next']['at'] }}{{ $d['giveback']['next']['left'] !== '' ? ' ('.$d['giveback']['next']['left'].' left)' : '' }}</span>@endif
                @if(($d['giveback']['by_hand'] ?? 0) > 0)<div class="ib-note" id="ib-held-hand">and {{ $d['giveback']['by_hand'] }} claimed on the Bridge itself: listed for the pilots, never handled by the site</div>@endif</td>
            </tr>
            <tr>
              <td>Give-back time on the Bridge</td>
              <td data-fact="giveback">@if($d['giveback']['hours'] === null) not known yet @elseif($d['giveback']['hours'] === 0) none is set @else {{ $d['giveback']['words'] }}{{ $d['giveback']['words'] !== $d['giveback']['hours'].' hours' ? ' ('.$d['giveback']['hours'].' hours)' : '' }} @endif</td>
            </tr>
            <tr>
              <td>Waiting to be told to the Bridge</td>
              <td data-fact="pending">{{ $s['pending'] ?? 0 }}@if(($s['failing'] ?? 0) > 0) <span class="ib-pill ib-warn">{{ $s['failing'] }} failed three times or more</span>@endif</td>
            </tr>
            <tr>
              <td>Last request to the Bridge</td>
              <td data-fact="last">{{ $d['last']['line'] ?? 'none yet' }}</td>
            </tr>
            <tr>
              <td>Our network was read</td>
              <td data-fact="networks_at">{{ $when($s['networks_at'] ?? null) ?? 'never' }}</td>
            </tr>
            <tr>
              <td>What waits at our gateways was read</td>
              <td data-fact="waiting_at">{{ $when($s['waiting_at'] ?? null) ?? 'never' }}</td>
            </tr>
            <tr>
              <td>The hourly cron of phpVMS last reached the module</td>
              <td data-fact="cron">{{ $when($s['cron_at'] ?? null) ?? 'never' }}</td>
            </tr>
          </table>

          <div class="ib-buttons" style="margin-top: 12px">
            <form method="post" action="{{ $base }}/check" id="ib-form-check">@csrf<button type="submit" class="btn btn-default btn-sm">Check the key</button></form>
            <form method="post" action="{{ $base }}/networks" id="ib-form-networks">@csrf<button type="submit" class="btn btn-default btn-sm">Read the network now</button></form>
            <form method="post" action="{{ $base }}/sync" id="ib-form-sync">@csrf<button type="submit" class="btn btn-default btn-sm">Run now</button></form>
          </div>
          <p class="ib-note">"Run now" does what the hourly cron of phpVMS does: bookings, accepted reports and the pieces we hold are brought in line with the Bridge.</p>
        </div>
      </div>
    </div>

    <div class="col-md-5">
      <div class="card border-blue-bottom">
        <div class="content">
          <h5>API key</h5>
          <form method="post" action="{{ $base }}/key" id="ib-form-key" autocomplete="off">
            @csrf
            <div class="form-group">
              <input type="password" name="bridge_key" value="" id="ib-key" class="form-control" autocomplete="new-password" spellcheck="false" placeholder="ib_...">
              <p class="ib-note">Make the key on the <a href="{{ $d['connection_url'] }}" target="_blank" rel="noopener">Connection page of the Bridge</a> and paste it here. It is kept on this server only and is never shown again.</p>
            </div>
            <div class="checkbox">
              <label><input type="hidden" name="connect" value="0"><input type="checkbox" name="connect" value="1" checked> Switch the connection on, check the key and read our network now</label>
            </div>
            <button type="submit" class="btn btn-success">Store the key</button>
          </form>
          @if(($s['key_state'] ?? 'none') !== 'none')
            <div class="ib-buttons" style="margin-top: 10px">
              <form method="post" action="{{ $base }}/key/remove" id="ib-form-key-remove">@csrf<button type="submit" class="btn btn-default btn-sm">Remove the key</button></form>
            </div>
          @endif
        </div>
      </div>

      <div class="card border-blue-bottom">
        <div class="content">
          <h5>Our network on the Bridge</h5>
          @if(!$d['net_known'])
            <p id="ib-network" data-known="0">Not read yet. It is read from the Bridge once the key is confirmed, and then every hour.</p>
          @else
            <table class="ib-net" id="ib-network" data-known="1" style="width: 100%">
              @forelse($d['network'] as $g)
                <tr data-gw="{{ $g['gw'] }}">
                  <td>{{ $g['gw'] }}<br><span class="ib-note">{{ $g['city'] }}</span></td>
                  <td>
                    @forelse($g['airports'] as $a)
                      <span class="ib-airport" data-airport="{{ $a['icao'] }}" data-flight="{{ $a['flight'] ? 1 : 0 }}" data-hold="{{ $a['hold'] ? 1 : 0 }}">{{ $a['icao'] }} {{ $a['city'] }}@if(!$a['flight']) <em>(no flight to book)</em>@elseif(!$a['hold']) <em>(no aircraft with a cargo hold)</em>@endif</span>
                    @empty
                      <span class="ib-note">No airport is named: nothing is taken here.</span>
                    @endforelse
                  </td>
                </tr>
              @empty
                <tr><td colspan="2">The Bridge holds no gateway of ours.</td></tr>
              @endforelse
            </table>
          @endif
          <p class="ib-note">Gateways and the airports beyond them are set on the <a href="{{ $d['connection_url'] }}" target="_blank" rel="noopener">Connection page of the Bridge</a>, not here. A booking takes freight only on a flight from a gateway to one of its airports.</p>
        </div>
      </div>
    </div>
  </div>

  <div class="row">
    <div class="col-md-7">
      <div class="card border-blue-bottom">
        <div class="content">
          <h5>Settings</h5>
          <form method="post" action="{{ $base }}/settings" id="ib-form-settings">
            @csrf
            <div class="ib-switch">
              <label><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @if($d['saved']['enabled'] ?? false) checked @endif> Connection to the Interline Bridge</label>
              <p class="ib-note">Off: the site sends nothing to the Bridge and reads nothing from it.</p>
            </div>
            <div class="ib-switch">
              <label><input type="hidden" name="claim" value="0"><input type="checkbox" name="claim" value="1" @if($d['saved']['claim'] ?? false) checked @endif> Take partner freight when a pilot books a flight</label>
              <p class="ib-note">The freight is claimed on the Bridge at the booking and delivered when the report is accepted. When this is off, nothing new is taken; freight already with a pilot is still delivered, or given back when the booking goes.</p>
            </div>

            <div class="form-group">
              <label>Flights that carry partner freight</label>
              <div class="radio"><label><input type="radio" name="flights" value="cargo" @if($d['flights'] !== 'all') checked @endif> Cargo flights only</label></div>
              <div class="radio"><label><input type="radio" name="flights" value="all" @if($d['flights'] === 'all') checked @endif> Every flight whose aircraft has a cargo hold</label></div>
            </div>

            <div class="form-group">
              <label>Airlines that carry partner freight</label>
              <input type="hidden" name="airlines_sent" value="1">
              <div class="ib-airlines">
                @forelse($d['site_airlines'] as $a)
                  <label><input type="checkbox" name="airlines[]" value="{{ $a['icao'] }}" @if($a['chosen']) checked @endif> {{ $a['icao'] }} {{ $a['name'] }}@if(!$a['active']) <span class="ib-note">(inactive)</span>@endif</label>
                @empty
                  <span class="ib-note">The site has no airlines yet.</span>
                @endforelse
              </div>
              <p class="ib-note">None ticked: every airline of the site.</p>
            </div>

            <div class="form-group">
              <label for="ib-share">Share of the cargo hold</label>
              <div>
                Partner freight may take up to
                <input type="number" name="share" id="ib-share" class="form-control ib-share" min="{{ $d['limits']['share']['min'] ?? 10 }}" max="{{ $d['limits']['share']['max'] ?? 100 }}" value="{{ $d['limits']['share']['value'] ?? 75 }}">
                % of the cargo capacity of the aircraft.
              </div>
              {{-- 1.0.3: a slider beside the box; it has no name - the box is what the form sends --}}
              <input type="range" id="ib-share-slider" class="ib-slider" min="{{ $d['limits']['share']['min'] ?? 10 }}" max="{{ $d['limits']['share']['max'] ?? 100 }}" step="1" value="{{ $d['limits']['share']['value'] ?? 75 }}" aria-label="Share of the cargo hold, in percent">
              <script>
                (function () {
                  var box = document.getElementById('ib-share'), bar = document.getElementById('ib-share-slider');
                  if (!box || !bar) { return; }
                  bar.addEventListener('input', function () { box.value = bar.value; });
                  box.addEventListener('input', function () {
                    var v = parseInt(box.value, 10);
                    if (!isNaN(v)) { bar.value = Math.max(+bar.min, Math.min(+bar.max, v)); }
                  });
                })();
              </script>
              <p class="ib-note">The capacity is the cargo capacity of the subfleet, or else its largest cargo fare. Default {{ $d['limits']['share']['default'] ?? 75 }} %.</p>
            </div>

            <div class="form-group" id="ib-pilot-interface">
              <label>Pilot interface</label>
              <div class="radio"><label><input type="radio" name="pilot_interface" value="full" @if(($d['pilot_interface'] ?? 'full') === 'full') checked @endif> Full visibility</label></div>
              <p class="ib-note">Show the freight board, shipment details, and flight and booking indicators.</p>
              <div class="radio"><label><input type="radio" name="pilot_interface" value="summary" @if(($d['pilot_interface'] ?? 'full') === 'summary') checked @endif> Flight summary only</label></div>
              <p class="ib-note">Show confirmed reserved cargo weight and the earliest known fly-by deadline in the flight and booking blocks.</p>
              <div class="radio"><label><input type="radio" name="pilot_interface" value="background" @if(($d['pilot_interface'] ?? 'full') === 'background') checked @endif> Background operation</label></div>
              <p class="ib-note">Hide pilot-facing Interline freight pages and blocks. All three modes leave automatic freight processing and normal flight planning unchanged.</p>
            </div>

            <div class="ib-switch" id="ib-show-names">
              <label><input type="hidden" name="names" value="0"><input type="checkbox" name="names" value="1" @if($d['show']['names'] ?? false) checked @endif> Show pilot names in the freight lists</label>
              <p class="ib-note">The freight board lists what your airline carries now and what it has delivered. Off: each piece names its flight only. On: it also names the pilot ID and name as phpVMS shows it (first name and last initial). This preference is retained if the pilot board is hidden; administrators can still open the board.</p>
            </div>

            <button type="submit" class="btn btn-success">Save</button>
          </form>
        </div>
      </div>
    </div>

    <div class="col-md-5">
      <div class="card border-blue-bottom">
        <div class="content">
          <h5>Partner freight on this site</h5>
          <ul id="ib-lots" class="ib-lots">
            @forelse($d['lots'] as $l)
              <li data-state="{{ $l['state'] }}"><strong>{{ $l['n'] }}</strong>{{ $l['word'] }}</li>
            @empty
              <li>No freight has been taken yet.</li>
            @endforelse
          </ul>
          <p class="ib-note">Administrators can always open the <a href="{{ url('/interlinebridge') }}">Interline freight board</a>. Pilot access and the optional theme blocks depend on the selected Pilot interface mode (see the README).</p>

          <div class="ib-danger-zone">
            <h5>Removing the module</h5>
            <p class="ib-note">Before the module is deleted in Admin - Modules, <a href="{{ $base }}/remove" id="ib-link-remove">remove all data of the module</a>: the freight our pilots hold goes back to the Bridge first. To update the module, do not remove the data: delete it in Admin - Modules and upload the new zip.</p>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
@endsection
