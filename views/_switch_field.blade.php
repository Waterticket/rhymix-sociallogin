{{-- 켜고 끄는 설정 항목. name, title, description, value를 받고, disabled가 참이면 변경할 수 없음 --}}
<div class="sla-row">
	<div class="sla-row-text">
		<label for="{{ $name }}">{{ $title }}</label>
		<p id="{{ $name }}_help">{!! $description !!}</p>
	</div>
	<span class="sla-switch">
		<input type="checkbox" role="switch" name="{{ $name }}" id="{{ $name }}" value="Y" aria-describedby="{{ $name }}_help" @checked($value === 'Y') @disabled(!empty($disabled)) />
		<i aria-hidden="true"></i>
	</span>
</div>
