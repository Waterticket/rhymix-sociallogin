@load('../../../member/tpl/js/signup_check.js')
@include('../../../member/skins/default/common_header.html')

<h1>{{ $lang->add_info_title }}</h1>
<p>{{ $lang->about_add_info }}</p>
@if ($XE_VALIDATOR_MESSAGE && $XE_VALIDATOR_ID === 'modules/sociallogin/add_info')
	<div class="message {{ $XE_VALIDATOR_MESSAGE_TYPE }}" role="alert">
		<p>{{ $XE_VALIDATOR_MESSAGE }}</p>
	</div>
@endif

<form id="fo_insert_member" action="./" method="post" enctype="multipart/form-data" class="form-horizontal">
	@csrf
	<input type="hidden" name="module" value="sociallogin" />
	<input type="hidden" name="act" value="procSocialloginMemberAddInfo" />
	<input type="hidden" name="mid" value="{{ $mid }}" />
	<input type="hidden" name="error_return_url" value="{{ getRequestUriByServerEnviroment() }}" />
	<input type="hidden" name="xe_validator_id" value="modules/sociallogin/add_info" />
	@foreach ($formTags as $formTag)
		<div class="control-group">
			<label for="{{ $formTag->name }}" class="control-label">{!! $formTag->title !!}</label>
			<div class="controls">
				@if ($formTag->name === 'signature')
					<input type="hidden" name="signature" value="" />
					{!! $editor !!}
				@else
					{!! $formTag->inputTag !!}
				@endif
			</div>
		</div>
	@endforeach
	<div class="btnArea" style="border-top:1px solid #ccc;padding-top:10px">
		<button type="submit" class="btn btn-inverse pull-right">{{ $lang->cmd_save }}</button>
		<a href="{{ $skip_url }}" class="btn pull-left">{{ $lang->cmd_add_info_later }}</a>
	</div>
</form>

@include('../../../member/skins/default/common_footer.html')
