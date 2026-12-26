{{-- 매뉴얼과 개발자 사이트 링크, 등록할 주소 --}}
@if ($manual_url || $console_url)
	<div class="sla-links">
		@if ($manual_url)
			<a href="{{ $manual_url }}" class="sla-btn is-tonal" target="_blank" rel="noopener noreferrer">{{ $lang->cmd_open_manual }}</a>
		@endif
		@if ($console_url)
			<a href="{{ $console_url }}" class="sla-btn" target="_blank" rel="noopener noreferrer">{{ $lang->cmd_open_console }}</a>
		@endif
	</div>
@endif
<h3>{{ $lang->urls_to_register }}</h3>
@foreach ($urls_to_register as $label => $url)
	<div class="sla-field">
		<label for="register_url_{{ $loop->index }}">{{ $label }}</label>
		<div class="sla-input-group">
			<input type="text" id="register_url_{{ $loop->index }}" class="sla-input is-code" value="{{ $url }}" readonly />
			<button type="button" class="sla-btn" data-copy="register_url_{{ $loop->index }}" data-copied="{{ $lang->msg_url_copied }}">{{ $lang->cmd_copy }}</button>
		</div>
	</div>
@endforeach
