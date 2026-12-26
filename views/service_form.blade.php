{{-- 기본 서비스(Google, Naver, Kakao, X, Apple)의 추가 및 수정 --}}
@php
	$steps = array_values(array_unique(array_merge(['register'], array_column($service_fields, 'step'))));
	// 수정할 때는 키 입력 단계부터 표시
	$initial_step = $is_new ? 0 : 1;
@endphp
@include('_header')

<div class="sl-admin">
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

				@if ($is_new && $step_index === count($steps) - 1)
					@include('_switch_field', ['name' => 'enabled', 'title' => $lang->enable_after_save, 'description' => $lang->about_enable_after_save, 'value' => 'Y'])
				@endif
			</section>
		@endforeach

		@include('_wizard_actions')
	</form>
</div>
