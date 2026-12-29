{{-- 서비스를 저장한 후 이어지는 연결 테스트 --}}
@php
	$failed_step = $test_result['failed_step'] ?? '';
	$is_success = $test_result && $failed_step === '';
	// 로그인에 성공했다면 키도 올바르므로 다시 점검하지 않음
	$checks = [
		'key' => $is_success ? 'valid' : 'wait',
		'login' => !$test_result ? 'wait' : ($failed_step === 'login' ? 'invalid' : 'valid'),
		'profile' => !$test_result || $failed_step === 'login' ? 'wait' : ($failed_step === 'profile' ? 'invalid' : 'valid'),
	];
	$extra_labels = [];
	foreach ($test_result['profile']['extra'] ?? [] as $name)
	{
		$extra_labels[] = lang('sociallogin.test_extra_' . $name);
	}
@endphp
@include('_header')

<div class="sl-admin">
	@include('_legacy_log_notice')
	<div class="sla-title sla-form-title">
		@include('_icon', ['service' => $service_key])
		<h2>{{ $service_title }} {{ $lang->service_step_test }}</h2>
	</div>

	<div class="sla-card sla-wizard" id="service_test" data-service="{{ $service_key }}" data-check="{{ $is_configured && !$is_success ? 'Y' : 'N' }}" data-tested="{{ $is_tested ? 'Y' : 'N' }}">
		<ol class="sla-steps">
			@foreach ($steps as $step_name)
				<li>
					<a class="is-done" href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminServiceForm', 'service' => $service_key, 'step' => $loop->index])">
						<span class="sla-step-no">{{ $loop->iteration }}</span>
						<span>{{ lang('sociallogin.service_step_' . $step_name) }}</span>
					</a>
				</li>
			@endforeach
			<li>
				<a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminServiceTest', 'service' => $service_key])" aria-current="step">
					<span class="sla-step-no">{{ count($steps) + 1 }}</span>
					<span>{{ $lang->service_step_test }}</span>
				</a>
			</li>
		</ol>

		<section data-step>
			<h3 class="sla-step-title">{{ $lang->service_step_test }}</h3>
			<p class="sla-step-desc">{{ $lang->about_step_test }}</p>

			@if (!$is_configured)
				<p class="sla-notice">{{ $lang->msg_service_not_configured }}</p>
			@endif

			@if ($is_success)
				<p class="sla-alert" role="status">{{ $is_enabled ? $lang->msg_test_success_enabled : $lang->msg_test_success }}</p>
			@elseif ($test_result)
				<div class="sla-alert is-error" role="alert">
					<p>{{ $test_result['error'] }}</p>
					@if ($test_result['detail'] !== '')
						<p class="sla-test-detail">{{ $test_result['detail'] }}</p>
					@endif
				</div>
			@endif

			<ul class="sla-checks">
				@foreach ($checks as $name => $status)
					<li data-status="{{ $status }}" @if ($name === 'key') id="key_check" @endif>
						<span class="sla-check-mark" aria-hidden="true"></span>
						<div @if ($name === 'key') role="status" @endif>
							<strong>{{ lang('sociallogin.test_' . $name) }}</strong>
							<p data-message>{{ lang('sociallogin.about_test_' . $name) }}</p>
							@if ($name === 'key')
								<p class="sla-test-detail" data-detail hidden></p>
							@endif
						</div>
						@if ($name === 'key')
							<button type="button" class="sla-btn is-small" data-check-key data-checking="{{ $lang->msg_test_key_checking }}" data-failed="{{ $lang->msg_service_request_failed }}" @disabled(!$is_configured)>{{ $lang->cmd_check_again }}</button>
						@else
							<span class="sla-check-state">{{ lang('sociallogin.test_status_' . $status) }}</span>
						@endif
					</li>
				@endforeach
			</ul>

			@if ($is_success)
				<h3>{{ $lang->test_profile_title }}</h3>
				<div class="sla-profile">
					@if ($test_result['profile']['image'] !== '')
						<img src="{{ $test_result['profile']['image'] }}" alt="{{ $lang->test_profile_image }}" width="64" height="64" referrerpolicy="no-referrer" />
					@endif
					<dl>
						<div><dt>{{ $lang->test_profile_id }}</dt><dd>{{ $test_result['profile']['id'] }}</dd></div>
						<div><dt>{{ $lang->test_profile_name }}</dt><dd>{{ $test_result['profile']['name'] }}</dd></div>
						<div><dt>{{ $lang->test_profile_email }}</dt><dd>{{ $test_result['profile']['email'] ?: $lang->test_profile_none }}</dd></div>
						@if ($test_result['profile']['image'] === '')
							<div><dt>{{ $lang->test_profile_image }}</dt><dd>{{ $lang->test_profile_none }}</dd></div>
						@endif
						@if ($test_result['profile']['extra'])
							<div><dt>{{ $lang->test_profile_extra }}</dt><dd>{{ implode(', ', $extra_labels) }}</dd></div>
						@endif
					</dl>
				</div>
				<p class="sla-help">{{ $lang->about_test_result }}</p>
				@if ($test_result['profile']['email'] === '')
					<p class="sla-notice">{{ $lang->msg_test_no_email }}</p>
				@endif
			@endif

			<form action="./" method="post" id="login_test_form" class="sla-links">
				<input type="hidden" name="module" value="sociallogin" />
				<input type="hidden" name="act" value="procSocialloginAdminStartTest" />
				<input type="hidden" name="service" value="{{ $service_key }}" />
				<button type="submit" class="sla-btn {{ $is_success ? '' : 'is-primary' }}" @disabled(!$is_configured)>{{ $test_result ? $lang->cmd_login_test_again : $lang->cmd_login_test }}</button>
			</form>
			<p class="sla-help" id="login_test_waiting" role="status" data-message="{{ $lang->msg_test_waiting }}"></p>

			@if (!$is_success)
				<details class="sla-details" @if ($test_result) open @endif>
					<summary>{{ $lang->test_trouble }}</summary>
					<p class="sla-help">{{ $lang->about_test_trouble }}</p>
					@if ($service_notice)
						<p class="sla-help">{{ $service_notice }}</p>
					@endif
					@include('_wizard_register')
				</details>
			@endif
		</section>

		<p class="sla-alert is-error" role="alert" id="test_error" data-failed="{{ $lang->msg_service_request_failed }}" hidden></p>
		<div class="sla-actions">
			<a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminServiceForm', 'service' => $service_key])" class="sla-btn">{{ $lang->cmd_edit_keys }}</a>
			<span>
				@if ($is_enabled || !$is_configured)
					<a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminSettingApi'])" class="sla-btn {{ $is_success ? 'is-primary' : '' }}">{{ $lang->cmd_to_service_list }}</a>
				@else
					<a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminSettingApi'])" class="sla-btn is-text">{{ $lang->cmd_enable_later }}</a>
					<button type="button" class="sla-btn {{ $is_success ? 'is-primary' : '' }}" data-enable-service data-redirect="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminSettingApi'])">{{ $is_success ? $lang->cmd_enable_service : $lang->cmd_enable_without_test }}</button>
				@endif
			</span>
		</div>
	</div>
</div>
