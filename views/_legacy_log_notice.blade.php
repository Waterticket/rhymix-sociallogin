{{-- 더 이상 사용하지 않는 예전 인증 기록 테이블의 안내와 삭제 버튼. 스크립트가 첫 번째 .sl-admin만 처리하므로 _header가 아니라 각 화면의 .sl-admin 안에서 불러옴 --}}
@if ($exists_legacy_log_table)
	<form action="./" method="post" class="sla-card sla-notice" data-confirm="{{ $lang->confirm_drop_legacy_log_table }}">
		<input type="hidden" name="module" value="sociallogin" />
		<input type="hidden" name="act" value="procSocialloginAdminDropLegacyLogTable" />
		<input type="hidden" name="return_act" value="{{ $act }}" />
		<strong>{{ $lang->legacy_log_table }}</strong>
		<p>{{ $lang->about_legacy_log_table }}</p>
		<button type="submit" class="sla-btn is-danger">{{ $lang->cmd_drop_legacy_log_table }}</button>
	</form>
@endif
