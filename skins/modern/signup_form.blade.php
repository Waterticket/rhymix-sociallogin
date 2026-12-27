@load('../../../member/tpl/js/signup_check.js')
@include('_header')

<header class="sl-header">
	<h1>{{ $lang->add_info_title }}</h1>
</header>
@include('_message')

<form id="fo_insert_member" action="./" method="post" enctype="multipart/form-data">
	@csrf
	<input type="hidden" name="module" value="sociallogin" />
	<input type="hidden" name="act" value="procSocialloginMemberSignup" />
	<input type="hidden" name="mid" value="{{ $mid }}" />
	<input type="hidden" name="error_return_url" value="{{ getRequestUriByServerEnviroment() }}" />
	<input type="hidden" name="xe_validator_id" value="modules/sociallogin/signup" />
	@if ($identifierForm->show)
		<div class="sl-field">
			<label for="{{ $identifierForm->name }}" class="sl-label"><em>*</em> {{ $identifierForm->title }}</label>
			<div class="sl-control">
				<input type="{{ $identifierForm->name === 'email_address' ? 'email' : 'text' }}" name="{{ $identifierForm->name }}" id="{{ $identifierForm->name }}" value="{{ $verified_email ?: $sns_email }}" @readonly($verified_email) required />
				@if ($email_confirmation_required === 'Y' && !$verified_email)
					<div class="help-block" data-email-code>
						<button type="button" class="sl-btn sl-btn-small" data-email-code-send data-resend="{{ $lang->cmd_resend_email_code }}">{{ $lang->cmd_send_email_code }}</button>
						<div data-email-code-form hidden>
							<input type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" aria-label="{{ $lang->email_code }}" placeholder="{{ $lang->email_code }}" />
							<button type="button" class="sl-btn sl-btn-small help-block" data-email-code-confirm>{{ $lang->cmd_confirm_email_code }}</button>
						</div>
					</div>
				@endif
				<p class="help-block" data-email-code-message role="status">{{ $verified_email ? $lang->msg_email_code_verified : '' }}</p>
			</div>
		</div>
	@endif
	@foreach ($formTags as $formTag)
		@include('_field')
	@endforeach
	@if (!empty($captcha) && $captcha->isTargetAction('signup'))
		<div class="sl-field">
			<div class="sl-label">{{ $lang->captcha }}</div>
			<div class="sl-control">{!! $captcha !!}</div>
		</div>
	@endif
	@if (!empty($privacy_policy_url))
		<p><a href="{{ $privacy_policy_url }}" class="sl-muted" target="_blank" rel="noopener noreferrer">{{ $lang->privacy_policy }}</a></p>
	@endif
	<div class="sl-actions">
		<a href="{{ getUrl('act', '', 'member_srl', '') }}" class="sl-btn">{{ $lang->cmd_cancel }}</a>
		<button type="submit" class="sl-btn sl-btn-primary">{{ $lang->cmd_registration }}</button>
	</div>
</form>

@include('_footer')
