@include('_header')

<div class="sl-admin">
	@include('_legacy_log_notice')
	<form action="./" method="post" class="sla-card">
		<input type="hidden" name="module" value="sociallogin" />
		<input type="hidden" name="act" value="procSocialloginAdminMigration" />
		<h2>{{ $lang->cmd_social_migration }}</h2>
		<p>{{ $lang->about_social_migration }}</p>
		@if (!$exists_sociallogin)
			<p class="sla-notice">{{ $lang->msg_not_exists_table_sociallogin }}</p>
		@elseif (!$exists_socialxe)
			<p class="sla-notice">{{ $lang->msg_not_exists_table_socialxe }}</p>
		@endif
		<button type="submit" class="sla-btn is-primary" @disabled(!$exists_sociallogin || !$exists_socialxe)>{{ $lang->cmd_do_social_migration }}</button>
	</form>
</div>
