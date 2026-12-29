{{-- 관리자 화면 공통 상단. 제목과 메시지는 다른 모듈과 같은 관리자 공통 스타일을 사용하므로 .sl-admin 밖에서 불러옴 --}}
@php
	$sl_tabs = [
		'cmd_dashboard' => ['dispSocialloginAdminDashboard'],
		'service_setting' => ['dispSocialloginAdminSettingApi', 'dispSocialloginAdminServiceForm', 'dispSocialloginAdminServiceTest'],
		'cmd_environment_setting' => ['dispSocialloginAdminSetting'],
		'cmd_log_record' => ['dispSocialloginAdminLogRecord'],
		'sns_list' => ['dispSocialloginAdminSnsList'],
	];
	if ($exists_socialxe)
	{
		$sl_tabs['cmd_social_migration'] = ['dispSocialloginAdminMigration'];
	}
@endphp
<div class="x_page-header">
	<h1>
		{{ $lang->sociallogin }}
		<a href="#aboutModule" data-toggle class="x_icon-question-sign">{{ $lang->help }}</a>
	</h1>
</div>
<p class="x_alert x_alert-info x_hide" id="aboutModule">{{ $lang->about_sociallogin }}</p>

<div class="sla-tabs">
	<nav aria-label="{{ $lang->sociallogin }}">
		@foreach ($sl_tabs as $label => $acts)
			<a href="@url(['module' => 'admin', 'act' => $acts[0]])" @if (in_array($act, $acts, true)) class="is-active" aria-current="page" @endif>{{ $lang->{$label} }}</a>
		@endforeach
	</nav>
	<div class="sla-tab-tools" data-tab-tools>
		{{-- 숨긴 설치 가이드를 다시 표시 --}}
		@if (isset($setup_guide))
			<form action="./" method="post" class="sla-guide-reopen" data-guide-toggle="N" @if (!$setup_guide->is_hidden) hidden @endif>
				<input type="hidden" name="module" value="sociallogin" />
				<input type="hidden" name="act" value="procSocialloginAdminToggleSetupGuide" />
				<input type="hidden" name="return_act" value="{{ $act }}" />
				<input type="hidden" name="hide" value="N" />
				<button type="submit">{{ $lang->setup_guide_tab }}</button>
			</form>
		@endif
		<a href="{{ \Rhymix\Modules\Sociallogin\Models\Service::MANUAL_INDEX_URL }}" target="_blank" rel="noopener noreferrer">{{ $lang->cmd_manual }}</a>
	</div>
</div>

@if (!empty($XE_VALIDATOR_MESSAGE))
	<div class="message {{ $XE_VALIDATOR_MESSAGE_TYPE }}" role="status">
		<p>{{ $XE_VALIDATOR_MESSAGE }}</p>
	</div>
@endif
