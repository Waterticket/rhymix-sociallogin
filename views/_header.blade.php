{{-- 관리자 화면 공통 상단. 제목과 메시지는 다른 모듈과 같은 관리자 공통 스타일을 사용하므로 .sl-admin 밖에서 불러옴 --}}
@php
	$sl_tabs = [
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

<nav class="sla-tabs" aria-label="{{ $lang->sociallogin }}">
	@foreach ($sl_tabs as $label => $acts)
		<a href="@url(['module' => 'admin', 'act' => $acts[0]])" @if (in_array($act, $acts, true)) class="is-active" aria-current="page" @endif>{{ $lang->{$label} }}</a>
	@endforeach
</nav>

@if (!empty($XE_VALIDATOR_MESSAGE))
	<div class="message {{ $XE_VALIDATOR_MESSAGE_TYPE }}" role="status">
		<p>{{ $XE_VALIDATOR_MESSAGE }}</p>
	</div>
@endif
