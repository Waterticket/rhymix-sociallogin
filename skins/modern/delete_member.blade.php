@include('_header')

<header class="sl-header">
	<h1>{{ $lang->delete_member_info }}</h1>
</header>
<div class="sl-message error">
	<p>{{ $lang->about_delete_member_info }}</p>
</div>
@include('_message')

<form action="./" method="post">
	@csrf
	<input type="hidden" name="module" value="sociallogin" />
	<input type="hidden" name="act" value="procSocialloginMemberLeave" />
	<input type="hidden" name="mid" value="{{ $mid }}" />
	<input type="hidden" name="error_return_url" value="{{ getRequestUriByServerEnviroment() }}" />
	<div class="sl-field">
		<label for="leave_nick_name" class="sl-label">{{ $lang->nick_name }}</label>
		<div class="sl-control">
			<input type="text" id="leave_nick_name" value="{{ $logged_info->nick_name }}" readonly />
		</div>
	</div>
	<div class="sl-actions">
		<button type="submit" class="sl-btn sl-btn-danger">{{ $lang->cmd_delete }}</button>
	</div>
</form>

@include('_footer')
