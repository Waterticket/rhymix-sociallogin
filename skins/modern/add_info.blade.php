@load('../../../member/tpl/js/signup_check.js')
@include('_header')

<header class="sl-header">
	<h1>{{ $lang->add_info_title }}</h1>
	<p>{{ $lang->about_add_info }}</p>
</header>
@include('_message')

<form id="fo_insert_member" action="./" method="post" enctype="multipart/form-data">
	@csrf
	<input type="hidden" name="module" value="sociallogin" />
	<input type="hidden" name="act" value="procSocialloginMemberAddInfo" />
	<input type="hidden" name="mid" value="{{ $mid }}" />
	<input type="hidden" name="error_return_url" value="{{ getRequestUriByServerEnviroment() }}" />
	<input type="hidden" name="xe_validator_id" value="modules/sociallogin/add_info" />
	@foreach ($formTags as $formTag)
		@include('_field')
	@endforeach
	<div class="sl-actions">
		<a href="{{ $skip_url }}" class="sl-btn">{{ $lang->cmd_add_info_later }}</a>
		<button type="submit" class="sl-btn sl-btn-primary">{{ $lang->cmd_save }}</button>
	</div>
</form>

@include('_footer')
