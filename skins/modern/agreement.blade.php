@include('_header')

<header class="sl-header">
	<h1>{{ $lang->agreement_title }}</h1>
	<p>{{ $is_signup ? $lang->about_agreement_signup : $lang->about_agreement_login }}</p>
</header>
@include('_message')

<form action="./" method="post">
	@csrf
	<input type="hidden" name="module" value="sociallogin" />
	<input type="hidden" name="act" value="procSocialloginMemberAgreement" />
	<input type="hidden" name="mid" value="{{ $mid }}" />
	<input type="hidden" name="error_return_url" value="{{ getRequestUriByServerEnviroment() }}" />
	<input type="hidden" name="xe_validator_id" value="modules/sociallogin/agreement" />
	@foreach ($agreements as $i => $agreement)
		<div class="sl-agreement">
			<div class="sl-agreement-title" id="agreement_title_{{ $i }}">
				{{ $agreement->title }}
				<span @class(['sl-badge', 'sl-badge-required' => $agreement->type === 'required'])>{{ $agreement->type === 'required' ? $lang->cmd_required : $lang->cmd_optional }}</span>
			</div>
			<div class="sl-agreement-text" tabindex="0" role="region" aria-labelledby="agreement_title_{{ $i }}">
				{!! $agreement->content !!}
			</div>
			<label class="sl-check" for="accept_agreement_{{ $i }}">
				<input type="checkbox" name="accept_agreement[{{ $i }}]" value="Y" id="accept_agreement_{{ $i }}" aria-describedby="agreement_title_{{ $i }}" @required($agreement->type === 'required') />
				{{ $lang->about_accept_agreement }}
			</label>
		</div>
	@endforeach
	@if (!empty($privacy_policy_url))
		<p><a href="{{ $privacy_policy_url }}" class="sl-muted" target="_blank" rel="noopener noreferrer">{{ $lang->privacy_policy }}</a></p>
	@endif
	<div class="sl-actions">
		<button type="submit" name="cancel" value="Y" class="sl-btn" formnovalidate>{{ $lang->cmd_cancel }}</button>
		<button type="submit" class="sl-btn sl-btn-primary">{{ $lang->cmd_agree_and_continue }}</button>
	</div>
</form>

@include('_footer')
