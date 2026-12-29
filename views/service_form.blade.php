{{-- 기본 서비스(Google, Naver, Kakao, X, Apple)의 추가 및 수정 --}}
@php
	// 수정할 때는 선택한 단계나 키 입력 단계부터 표시
	$initial_step = $is_new ? 0 : max(0, min(intval($step ?? 1), count($steps) - 1));
@endphp
@include('_header')

<div class="sl-admin">
	@include('_legacy_log_notice')
	<div class="sla-title sla-form-title">
		@include('_icon', ['service' => $service_key])
		<h2>{{ $service_title }} {{ $is_new ? $lang->cmd_add_service : $lang->cmd_edit_service }}</h2>
	</div>

	<form action="./" method="post" enctype="multipart/form-data" class="sla-card sla-wizard" data-wizard="{{ $initial_step }}" data-new="{{ $is_new ? 'Y' : 'N' }}" novalidate>
		<input type="hidden" name="module" value="sociallogin" />
		<input type="hidden" name="act" value="procSocialloginAdminSaveService" />
		<input type="hidden" name="service" value="{{ $service_key }}" />
		<input type="hidden" name="is_new" value="{{ $is_new ? 'Y' : 'N' }}" />
		@include('_wizard_steps')

		@foreach ($steps as $step_index => $step)
			<section data-step @if ($step_index !== $initial_step) hidden @endif>
				<h3 class="sla-step-title" tabindex="-1">{{ lang('sociallogin.service_step_' . $step) }}</h3>
				<p class="sla-step-desc">{{ sprintf(lang('sociallogin.about_step_' . $step), $service_title) }}</p>

				@if ($step === 'register')
					<p class="sla-notice">{{ lang('sociallogin.notice_' . $service_key) }}</p>
					@include('_wizard_register')
				@endif

				@if ($step === 'key' && $service_key === 'google')
					{{-- 파일은 브라우저에서 읽기만 하므로, 서버로 전송되지 않도록 name을 지정하지 않음 --}}
					<div class="sla-field">
						<label for="google_client_json">{{ $lang->google_client_json }} <small>{{ $lang->optional_field }}</small></label>
						<input type="file" id="google_client_json" class="sla-input" accept=".json,application/json" aria-describedby="google_client_json_help" />
						<p id="google_client_json_result" class="sla-alert" role="status" data-success="{{ $lang->msg_google_client_json_loaded }}" data-invalid="{{ $lang->msg_google_client_json_invalid }}" hidden></p>
						<p class="sla-help" id="google_client_json_help">{{ $lang->about_google_client_json }}</p>
					</div>
				@endif

				@foreach ($service_fields as $name => $field)
					@if ($field['step'] === $step)
						@php
							$field_value = get_object_vars($config)[$service_key . '_' . $name] ?? '';
						@endphp
						<div class="sla-field">
							<label for="{{ $name }}">{{ $field['label'] }} @if (!empty($field['optional'])) <small>{{ $lang->optional_field }}</small> @endif</label>
							@if (!empty($field['secret']))
								<div class="sla-input-group">
									<input type="password" name="{{ $name }}" id="{{ $name }}" class="sla-input is-code" value="{{ $field_value|escape }}" autocomplete="new-password" aria-describedby="{{ $name }}_help" @required(empty($field['optional'])) />
									<button type="button" class="sla-btn" data-reveal="{{ $name }}" data-hide="{{ $lang->cmd_hide_secret }}">{{ $lang->cmd_show_secret }}</button>
								</div>
							@else
								<input type="text" name="{{ $name }}" id="{{ $name }}" class="sla-input is-code" value="{{ $field_value|escape }}" autocomplete="off" spellcheck="false" aria-describedby="{{ $name }}_help" @required(empty($field['optional'])) />
							@endif
							<p class="sla-help" id="{{ $name }}_help">{!! lang('sociallogin.about_' . $service_key . '_' . $name) !!}</p>
						</div>
					@endif
				@endforeach

				@if ($step === 'file')
					<div class="sla-field">
						<label for="apple_file">{{ $lang->apple_key_file }}</label>
						<input type="file" name="apple_file" id="apple_file" class="sla-input" accept=".p8" aria-describedby="apple_file_help" @required(!$has_apple_file) />
						<p class="sla-help" id="apple_file_help">{{ $has_apple_file ? $lang->about_apple_key_file_saved : $lang->about_apple_key_file }}</p>
					</div>
				@endif
			</section>
		@endforeach

		@include('_wizard_actions')
	</form>
</div>
