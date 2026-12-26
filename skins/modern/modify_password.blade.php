@include('_header')

<header class="sl-header">
	<h1>{{ $lang->cmd_modify_member_password }}</h1>
</header>
@include('_message')

<form id="fo_insert_member" action="./" method="post">
	@csrf
	<input type="hidden" name="module" value="sociallogin" />
	<input type="hidden" name="act" value="procSocialloginMemberModifyPassword" />
	<input type="hidden" name="mid" value="{{ $mid }}" />
	<input type="hidden" name="error_return_url" value="{{ getRequestUriByServerEnviroment() }}" />
	<input type="hidden" name="xe_validator_id" value="modules/sociallogin/modify_password" />
	<div class="sl-field">
		<label for="uid" class="sl-label">{{ lang($identifier) }}</label>
		<div class="sl-control">
			<input type="text" id="uid" value="{{ $formValue }}" autocomplete="username" readonly />
		</div>
	</div>
	<div class="sl-field">
		<label for="npw1" class="sl-label">{{ $lang->password1 }}</label>
		<div class="sl-control">
			<input type="password" name="password1" id="npw1" autocomplete="new-password" aria-describedby="npw1_help" required />
			<p class="help-block" id="npw1_help">{{ $lang->about_password_strength[$member_config->password_strength] }}</p>
		</div>
	</div>
	<div class="sl-field">
		<label for="npw2" class="sl-label">{{ $lang->password2 }}</label>
		<div class="sl-control">
			<input type="password" name="password2" id="npw2" autocomplete="new-password" required />
		</div>
	</div>
	<div class="sl-actions">
		<button type="submit" class="sl-btn sl-btn-primary">{{ $lang->cmd_registration }}</button>
	</div>
</form>

@include('_footer')
