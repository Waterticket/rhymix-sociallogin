@include('../../../member/skins/default/common_header.html')

<h1>{{ $lang->agreement_title }}</h1>
<p>{{ $is_signup ? $lang->about_agreement_signup : $lang->about_agreement_login }}</p>
@if ($XE_VALIDATOR_MESSAGE && $XE_VALIDATOR_ID === 'modules/sociallogin/agreement')
	<div class="message {{ $XE_VALIDATOR_MESSAGE_TYPE }}" role="alert">
		<p>{{ $XE_VALIDATOR_MESSAGE }}</p>
	</div>
@endif

<form action="./" method="post" class="form-horizontal">
	@csrf
	<input type="hidden" name="module" value="sociallogin" />
	<input type="hidden" name="act" value="procSocialloginMemberAgreement" />
	<input type="hidden" name="mid" value="{{ $mid }}" />
	<input type="hidden" name="error_return_url" value="{{ getRequestUriByServerEnviroment() }}" />
	<input type="hidden" name="xe_validator_id" value="modules/sociallogin/agreement" />
	@foreach ($agreements as $i => $agreement)
		<div class="agreement">
			<div class="title" id="agreement_title_{{ $i }}">
				{{ $agreement->title }}
				({{ $agreement->type === 'required' ? $lang->cmd_required : $lang->cmd_optional }})
			</div>
			<div class="text" tabindex="0" role="region" aria-labelledby="agreement_title_{{ $i }}">
				{!! $agreement->content !!}
			</div>
			<div class="confirm">
				<label for="accept_agreement_{{ $i }}">
					<input type="checkbox" name="accept_agreement[{{ $i }}]" value="Y" id="accept_agreement_{{ $i }}" aria-describedby="agreement_title_{{ $i }}" @required($agreement->type === 'required') />
					{{ $lang->about_accept_agreement }}
				</label>
			</div>
		</div>
	@endforeach
	@if (!empty($privacy_policy_url))
		<p><a href="{{ $privacy_policy_url }}" target="_blank" rel="noopener noreferrer">{{ $lang->privacy_policy }}</a></p>
	@endif
	<div class="btnArea" style="border-top:1px solid #ccc;padding-top:10px">
		<button type="submit" class="btn btn-inverse pull-right">{{ $lang->cmd_agree_and_continue }}</button>
		<button type="submit" name="cancel" value="Y" class="btn pull-left" formnovalidate>{{ $lang->cmd_cancel }}</button>
	</div>
</form>

@include('../../../member/skins/default/common_footer.html')
