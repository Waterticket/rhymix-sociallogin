{{-- 처음 설치한 관리자를 위한 4단계 안내. 숨기면 상단 탭의 버튼으로 다시 볼 수 있음 --}}
@php
	$guide_manual = \Rhymix\Modules\Sociallogin\Models\Service::class;
	$guide_steps = [
		'register' => $setup_guide->has_configured_service,
		'test' => $setup_guide->is_test_done,
		'buttons' => $setup_guide->is_buttons_done,
		'launch' => false,
	];
	// 매뉴얼에서 문제 해결 방법을 설명하는 위치
	$guide_troubles = [
		'register' => [
			'services' => $guide_manual::MANUAL_SERVICES_URL,
			'callback' => $guide_manual::MANUAL_SERVICES_URL . '#콜백-주소',
		],
		'test' => [
			'login_error' => $guide_manual::MANUAL_INDEX_URL . '#문제가-생겼을-때',
			'profile' => $guide_manual::MANUAL_SERVICES_URL . '#받아오는-정보',
		],
		'buttons' => [
			'no_button' => $guide_manual::MANUAL_LAYOUT_URL . '#버튼이-보이지-않을-때',
			'layout' => $guide_manual::MANUAL_LAYOUT_URL,
		],
		'launch' => [
			'publish' => $guide_manual::MANUAL_INDEX_URL . '#서비스별-안내',
			'same_email' => $guide_manual::MANUAL_SETTINGS_URL . '#이미-가입한-이메일이라며-sns-로그인이-되지-않습니다',
			'settings' => $guide_manual::MANUAL_SETTINGS_URL . '#처음-설치했다면',
		],
	];
@endphp
<div data-setup-guide>
	<p class="sla-alert is-error" role="alert" data-error data-failed="{{ $lang->msg_service_request_failed }}" hidden></p>

	<section class="sla-card sla-guide" aria-labelledby="setup_guide_title" @if ($setup_guide->is_hidden) hidden @endif>
		<div class="sla-guide-head">
			<div>
				<h2 id="setup_guide_title" tabindex="-1">{{ $lang->setup_guide_title }}</h2>
				<p>{{ $lang->about_setup_guide }}</p>
			</div>
			<div class="sla-guide-actions">
				<a href="{{ $guide_manual::MANUAL_INDEX_URL }}" class="sla-btn is-small" target="_blank" rel="noopener noreferrer">{{ $lang->cmd_open_manual_index }}</a>
				<form action="./" method="post" data-guide-toggle="Y">
					<input type="hidden" name="module" value="sociallogin" />
					<input type="hidden" name="act" value="procSocialloginAdminToggleSetupGuide" />
					<input type="hidden" name="return_act" value="{{ $act }}" />
					<input type="hidden" name="hide" value="Y" />
					<button type="submit" class="sla-btn is-text is-small">{{ $lang->cmd_hide_setup_guide }}</button>
				</form>
			</div>
		</div>

		<ol class="sla-guide-steps" role="tablist" aria-labelledby="setup_guide_title">
			@foreach ($guide_steps as $step_name => $is_done)
				<li role="presentation">
					<button type="button" role="tab" id="guide_tab_{{ $step_name }}" aria-controls="guide_panel_{{ $step_name }}" aria-selected="{{ $step_name === $setup_guide->default_step ? 'true' : 'false' }}" tabindex="{{ $step_name === $setup_guide->default_step ? '0' : '-1' }}" @if ($is_done) class="is-done" @endif>
						<span class="sla-step-no" data-step-no="{{ $loop->iteration }}" @if ($is_done) aria-hidden="true" @endif>{{ $is_done ? '✓' : $loop->iteration }}</span>
						<span>{{ lang('sociallogin.setup_guide_step_' . $step_name) }}</span>
						<span class="sla-sr-only" @if (!$is_done) hidden @endif>{{ $lang->setup_guide_done }}</span>
					</button>
				</li>
			@endforeach
		</ol>

		@foreach ($guide_troubles as $step_name => $links)
			<div class="sla-guide-panel" role="tabpanel" id="guide_panel_{{ $step_name }}" aria-labelledby="guide_tab_{{ $step_name }}" @if ($step_name !== $setup_guide->default_step) hidden @endif>
				<p>{!! lang('sociallogin.about_setup_guide_' . $step_name) !!}</p>

				@if ($step_name === 'register')
					<ul class="sla-guide-list">
						<li>{!! $lang->setup_guide_register_callback !!}</li>
						<li>{{ $lang->setup_guide_register_keys }}</li>
					</ul>
					<div class="sla-links">
						@if ($act === 'dispSocialloginAdminSettingApi')
							<button type="button" class="sla-btn is-primary" data-dialog="service_picker">{{ $lang->cmd_add_service }}</button>
						@else
							<a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminSettingApi'])" class="sla-btn is-primary">{{ $lang->cmd_go_service_setting }}</a>
						@endif
					</div>
				@elseif ($step_name === 'test')
					@if ($setup_guide->has_enabled_service && !$setup_guide->is_sns_login_enabled)
						<p class="sla-notice">{!! sprintf($lang->setup_guide_sns_login_disabled, getUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminSetting')) !!}</p>
					@endif
					<ul class="sla-guide-list">
						<li>{{ $lang->setup_guide_test_callback }}</li>
						<li>{{ $lang->setup_guide_test_email }}</li>
					</ul>
				@elseif ($step_name === 'buttons')
					<div class="sla-field">
						<label for="guide_login_url">{{ $lang->setup_guide_login_url }}</label>
						<div class="sla-input-group">
							<input type="text" id="guide_login_url" class="sla-input is-code" value="{{ $setup_guide->login_url }}" aria-describedby="guide_login_url_help" readonly />
							<button type="button" class="sla-btn" data-copy="guide_login_url" data-copied="{{ $lang->msg_url_copied }}">{{ $lang->cmd_copy }}</button>
						</div>
						<p class="sla-help" id="guide_login_url_help">{{ $lang->about_setup_guide_login_url }}</p>
					</div>
					<details class="sla-details">
						<summary>{{ $lang->setup_guide_no_button_title }}</summary>
						<div class="sla-guide-cause is-row">
							<div>
								<h3>{{ $lang->setup_guide_check_layout_title }}</h3>
								<p>{{ $lang->about_setup_guide_check_layout }}</p>
							</div>
							<a href="@url(['module' => 'admin', 'act' => 'dispLayoutAdminInstalledList'])" class="sla-btn is-small" target="_blank" rel="noopener noreferrer">{{ $lang->cmd_open_layout_setting }}</a>
						</div>
						<div class="sla-guide-cause">
							<h3>{{ $lang->setup_guide_code_title }}</h3>
							<ul class="sla-guide-list">
								<li>{!! $lang->setup_guide_code_member !!}</li>
								<li>{!! $lang->setup_guide_code_layout !!}</li>
								<li>{!! $lang->about_setup_guide_code !!}</li>
							</ul>
							<div class="sla-code-grid">
								<div>
									<div class="sla-code-head">
										<label for="guide_code_blade">{{ $lang->setup_guide_code_blade }}</label>
										<button type="button" class="sla-btn is-small" data-copy="guide_code_blade" data-copied="{{ $lang->msg_url_copied }}">{{ $lang->cmd_copy }}</button>
									</div>
									@verbatim
<textarea id="guide_code_blade" class="sla-input is-code" rows="3" spellcheck="false" readonly>
@if (!$this->user->isMember() && class_exists('Rhymix\Modules\Sociallogin\Api\SocialLogin'))
    {!! \Rhymix\Modules\Sociallogin\Api\SocialLogin::getButtons() !!}
@endif</textarea>
									@endverbatim
								</div>
								<div>
									<div class="sla-code-head">
										<label for="guide_code_xe">{{ $lang->setup_guide_code_xe }}</label>
										<button type="button" class="sla-btn is-small" data-copy="guide_code_xe" data-copied="{{ $lang->msg_url_copied }}">{{ $lang->cmd_copy }}</button>
									</div>
									@verbatim
<textarea id="guide_code_xe" class="sla-input is-code" rows="3" spellcheck="false" readonly>
<!--@if(!$this->user->isMember() && class_exists('Rhymix\Modules\Sociallogin\Api\SocialLogin'))-->
    {\Rhymix\Modules\Sociallogin\Api\SocialLogin::getButtons()|noescape}
<!--@endif--></textarea>
									@endverbatim
								</div>
							</div>
						</div>
						<div class="sla-guide-cause is-row">
							<div>
								<h3>{{ $lang->setup_guide_custom_design_title }}</h3>
								<p>{{ $lang->about_setup_guide_custom_design }}</p>
							</div>
							<a href="{{ $guide_manual::MANUAL_LAYOUT_URL }}#방법-2-직접-디자인하기" class="sla-btn is-small" target="_blank" rel="noopener noreferrer">{{ $lang->cmd_custom_design_button }}</a>
						</div>
					</details>
				@else
					<ul class="sla-checks">
						<li>
							<div>
								<strong>{{ $lang->setup_guide_publish }}</strong>
								<p>{{ $lang->about_setup_guide_publish }}</p>
							</div>
						</li>
						<li>
							<div>
								<strong>{{ $lang->use_sns_manage }}</strong>
								<p>{{ $lang->about_setup_guide_sns_manage }}</p>
							</div>
							<span class="sla-badge {{ $setup_guide->is_sns_manage_enabled ? 'is-success' : '' }}">{{ $setup_guide->is_sns_manage_enabled ? $lang->setup_guide_state_on : $lang->service_disabled }}</span>
						</li>
						<li>
							<div>
								<strong>{{ $lang->delete_auto_log_record }}</strong>
								<p>{{ $lang->about_setup_guide_auto_delete }}</p>
							</div>
							<span class="sla-badge {{ $setup_guide->auto_delete_days > 0 && $setup_guide->auto_delete_days <= 30 ? 'is-success' : '' }}">{{ $setup_guide->auto_delete_days > 0 ? sprintf($lang->setup_guide_state_days, $setup_guide->auto_delete_days) : $lang->setup_guide_state_unused }}</span>
						</li>
					</ul>
				@endif

				@if ($step_name !== 'register')
					<div class="sla-links" data-guide-step-actions="{{ $step_name }}">
						{{-- 이전 단계로 돌아가면 그 단계의 완료 표시를 취소. 서비스 추가는 입력한 키로 자동 확인하므로 화면만 이동 --}}
						@if ($step_name === 'test')
							<button type="button" class="sla-btn" data-guide-prev="register">{{ $lang->cmd_setup_guide_prev }}</button>
						@else
							<form action="./" method="post" data-guide-complete="{{ $step_name === 'buttons' ? 'test' : 'buttons' }}" data-target-step="{{ $step_name === 'buttons' ? 'test' : 'buttons' }}">
								<input type="hidden" name="module" value="sociallogin" />
								<input type="hidden" name="act" value="procSocialloginAdminCompleteSetupStep" />
								<input type="hidden" name="return_act" value="{{ $act }}" />
								<input type="hidden" name="step" value="{{ $step_name === 'buttons' ? 'test' : 'buttons' }}" />
								<input type="hidden" name="done" value="N" />
								<button type="submit" class="sla-btn">{{ $lang->cmd_setup_guide_prev }}</button>
							</form>
						@endif

						@if ($step_name === 'launch')
							@if ($act === 'dispSocialloginAdminSettingApi')
								<a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminSetting'])" class="sla-btn">{{ $lang->cmd_check_module_setting }}</a>
							@endif
							<form action="./" method="post" data-guide-toggle="Y" data-guide-spotlight="Y">
								<input type="hidden" name="module" value="sociallogin" />
								<input type="hidden" name="act" value="procSocialloginAdminToggleSetupGuide" />
								<input type="hidden" name="return_act" value="{{ $act }}" />
								<input type="hidden" name="hide" value="Y" />
								<button type="submit" class="sla-btn is-primary">{{ $lang->cmd_finish_setup_guide }}</button>
							</form>
						@else
							{{-- 서비스 관리 화면에는 바로 아래 목록에 서비스마다 테스트 버튼이 있음 --}}
							@if ($step_name === 'test' && $act !== 'dispSocialloginAdminSettingApi')
								<a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminSettingApi'])" class="sla-btn">{{ $lang->cmd_go_service_setting }}</a>
							@endif
							{{-- 자동으로 확인할 수 없는 단계는 관리자가 직접 완료로 표시 --}}
							<form action="./" method="post" data-guide-complete="{{ $step_name }}" data-target-step="{{ $step_name === 'test' ? 'buttons' : 'launch' }}">
								<input type="hidden" name="module" value="sociallogin" />
								<input type="hidden" name="act" value="procSocialloginAdminCompleteSetupStep" />
								<input type="hidden" name="return_act" value="{{ $act }}" />
								<input type="hidden" name="step" value="{{ $step_name }}" />
								<input type="hidden" name="done" value="Y" />
								<button type="submit" class="sla-btn is-primary">{{ lang('sociallogin.cmd_setup_guide_done_' . $step_name) }}</button>
							</form>
						@endif
					</div>
				@endif

				<p class="sla-guide-trouble">
					<strong>{{ $lang->setup_guide_trouble }}</strong>
					@foreach ($links as $name => $url)
						<a href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ lang('sociallogin.setup_guide_link_' . $name) }}</a>
					@endforeach
				</p>
			</div>
		@endforeach
	</section>

	{{-- 설치를 완료하고 닫으면 상단 탭의 설치 안내와 사용 설명서 위치를 알려줌 --}}
	<dialog class="sla-spotlight" data-spotlight aria-labelledby="setup_guide_spotlight_title">
		<div class="sla-spotlight-ring" data-spotlight-ring aria-hidden="true"></div>
		<div class="sla-spotlight-tip" data-spotlight-tip>
			<span class="sla-spotlight-arrow" data-spotlight-arrow aria-hidden="true"></span>
			<strong id="setup_guide_spotlight_title">{{ $lang->setup_guide_spotlight_title }}</strong>
			<p>{!! $lang->about_setup_guide_spotlight !!}</p>
			<small>{{ $lang->setup_guide_spotlight_close }}</small>
		</div>
	</dialog>
</div>
