{{-- 단계 표시. 수정할 때는 원하는 단계로 바로 이동할 수 있음 --}}
<ol class="sla-steps">
	@foreach ($steps as $step)
		<li>
			<button type="button" data-goto="{{ $loop->index }}" @disabled($is_new && $loop->index > $initial_step) @if ($loop->index === $initial_step) aria-current="step" @endif>
				<span class="sla-step-no">{{ $loop->iteration }}</span>
				<span>{{ lang('sociallogin.service_step_' . $step) }}</span>
			</button>
		</li>
	@endforeach
</ol>
