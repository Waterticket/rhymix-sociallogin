<p class="sla-alert is-error" role="alert" data-error data-failed="{{ $lang->msg_service_request_failed }}" hidden></p>
<div class="sla-actions">
	<a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminSettingApi'])" class="sla-btn is-text">{{ $lang->cmd_cancel }}</a>
	<span>
		<button type="button" class="sla-btn" data-prev @if ($initial_step === 0) hidden @endif>{{ $lang->cmd_prev }}</button>
		<button type="button" class="sla-btn {{ $is_new ? 'is-primary' : '' }}" data-next @if ($initial_step === count($steps) - 1) hidden @endif>{{ $lang->cmd_next }}</button>
		<button type="submit" class="sla-btn is-primary" data-save @if ($is_new) hidden @endif>{{ $lang->cmd_save_and_test }}</button>
	</span>
</div>
