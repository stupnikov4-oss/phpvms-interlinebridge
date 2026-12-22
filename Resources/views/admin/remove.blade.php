{{--
  Interline Bridge: "Remove all data" - what would be removed ($plan) and the form, or what was removed ($done).
  The checks of the module read this page by the ids below: keep them when the look changes.
--}}
@extends('admin.app')
@section('title', 'Interline Bridge')

@section('actions')
  <li><a href="{{ url('/admin/interlinebridge') }}"><i class="ti-arrow-left"></i>Back to Interline Bridge</a></li>
@endsection

@section('css')
  #ib-remove h5 { margin: 0 0 12px; font-weight: 600; }
  #ib-remove label { text-transform: none; }
  #ib-remove .ib-box { border-left: 4px solid #d9a21b; background: #fdf6e3; color: #4d3a00; border-radius: 3px; padding: 10px 14px; margin: 0 0 14px; }
  #ib-remove .ib-box.ib-done { border-color: #3c9a5f; background: #eef8f1; color: #1d4d2e; }
  #ib-remove .ib-box p { margin: 0 0 6px; }
  #ib-remove .ib-box p:last-child { margin-bottom: 0; }
  #ib-remove .ib-plan { margin: 0 0 14px; padding-left: 20px; }
  #ib-remove .ib-plan li { margin-bottom: 4px; }
  #ib-remove .ib-note { color: #777; font-size: 12px; }
  #ib-remove .ib-confirm { max-width: 320px; display: inline-block; margin: 0 8px 0 4px; font-family: monospace; }
  #ib-remove .ib-steps { margin: 0 0 6px; padding-left: 20px; }
@endsection

@section('content')
<div id="ib-remove">
  <div class="card border-blue-bottom">
    <div class="content">
      @if(is_array($message))
        <div id="ib-flash" class="alert {{ $message[0] === 'ok' ? 'alert-success' : 'alert-danger' }}" data-kind="{{ $message[0] === 'ok' ? 'ok' : 'bad' }}" role="alert"><strong>{{ $message[1] }}</strong></div>
      @endif

      @if($done !== null)
        <h5>All data of the module is removed</h5>
        <div id="ib-removed">
          <div class="ib-box ib-done" role="status">
            <p><strong>Removed.</strong> {{ count($done['tables']) }} {{ count($done['tables']) === 1 ? 'table' : 'tables' }}, {{ $done['migrations'] }} migration {{ $done['migrations'] === 1 ? 'record' : 'records' }}, the files of the module in storage (the API key among them){{ $done['log'] ? ' and its request log' : '' }}.</p>
            @if($done['held'] > 0)
              <p>{{ $done['released'] }} of {{ $done['held'] }} partner {{ $done['held'] === 1 ? 'piece' : 'pieces' }} our pilots held {{ $done['released'] === 1 ? 'was' : 'were' }} given back to the Bridge.{{ $done['released'] < $done['held'] ? ' The Bridge takes the others back by its give-back time.' : '' }}</p>
            @endif
            <p>@if($done['disabled'])The module is now switched off.@else The module could not be switched off: switch it off in Admin - Modules.@endif</p>
          </div>
        </div>
        <p>Next: delete the module in <a href="{{ url('/admin/modules') }}">Admin - Modules</a>. If the theme shows the two blocks of the module, they disappear by themselves; the lines in the theme can stay or go.</p>
      @else
        <h5>Remove all data of the module</h5>
        <p>This removes everything the Interline Bridge module keeps on this site:</p>
        <ul id="ib-plan" class="ib-plan">
          @foreach($plan['tables'] as $table => $rows)
            <li>the table {{ $table }} ({{ $rows }} {{ $rows === 1 ? 'row' : 'rows' }})</li>
          @endforeach
          <li>{{ $plan['migrations'] }} migration {{ $plan['migrations'] === 1 ? 'record' : 'records' }}</li>
          @if($plan['folder'])
            <li>the files in storage/app/interlinebridge{{ $plan['has_key'] ? ' - the API key among them' : '' }}</li>
          @endif
          @if($plan['log'])
            <li>the request log storage/logs/interlinebridge.log</li>
          @endif
        </ul>
        @if($plan['held'] > 0)
          <div class="ib-box" role="alert"><span id="ib-plan-held">{{ $plan['held'] }} partner {{ $plan['held'] === 1 ? 'piece is' : 'pieces are' }} with our pilots now: {{ $plan['held'] === 1 ? 'it is' : 'they are' }} given back to the Bridge first.</span></div>
        @endif
        @if(($plan['by_hand'] ?? 0) > 0)
          <p id="ib-plan-hand" class="ib-note">{{ $plan['by_hand'] }} partner {{ $plan['by_hand'] === 1 ? 'piece was' : 'pieces were' }} claimed on the Bridge itself: the site does not give {{ $plan['by_hand'] === 1 ? 'it' : 'them' }} back - {{ $plan['by_hand'] === 1 ? 'it stays' : 'they stay' }} with whoever took {{ $plan['by_hand'] === 1 ? 'it' : 'them' }} there.</p>
        @endif
        <p>Nothing of phpVMS itself is touched: flights, bookings and reports stay as they are. Afterwards the module is switched off and can be deleted in Admin - Modules.</p>
        <p class="ib-note">Only updating the module? Do not remove the data: delete the module in Admin - Modules and upload the new zip. The key, the settings and the freight stay.</p>

        <form method="post" action="{{ url('/admin/interlinebridge/remove') }}" id="ib-form-remove" autocomplete="off">
          @csrf
          <div class="form-group">
            <label for="ib-confirm">To confirm, type <strong>{{ $confirm }}</strong></label><br>
            <input type="text" name="confirm" id="ib-confirm" class="form-control ib-confirm" value="" spellcheck="false">
            <button type="submit" class="btn btn-danger">Remove all data</button>
            <a href="{{ url('/admin/interlinebridge') }}" class="btn btn-default">Cancel</a>
          </div>
        </form>
      @endif
    </div>
  </div>
</div>
@endsection
