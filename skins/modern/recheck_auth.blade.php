@include('_header')

<header class="sl-header">
	<h1>{{ $use_password_auth ? '본인 확인' : 'SNS 인증' }}</h1>
	<p>{{ $use_password_auth ? $lang->about_register_auth_password : '본인 확인을 위해 연결된 SNS 계정으로 인증해 주세요.' }}</p>
</header>
@include('_message')

@if ($use_password_auth)
	<form action="./" method="post">
		@csrf
		<input type="hidden" name="module" value="sociallogin" />
		<input type="hidden" name="act" value="procSocialloginMemberAuthPassword" />
		<input type="hidden" name="mid" value="{{ $mid }}" />
		<input type="hidden" name="error_return_url" value="{{ getRequestUriByServerEnviroment() }}" />
		<div class="sl-field">
			<label for="recheck_password" class="sl-label">{{ $lang->password }}</label>
			<div class="sl-control">
				<input type="password" name="password" id="recheck_password" autocomplete="current-password" required />
			</div>
		</div>
		<div class="sl-actions">
			<button type="submit" class="sl-btn sl-btn-primary">{{ $lang->cmd_confirm }}</button>
		</div>
	</form>
	@if ($member_sns_list)
		<p class="sl-muted">{{ $lang->about_register_auth_sns }}</p>
	@endif
@endif

<ul class="sl-login-list">
	@foreach ($member_sns_list ?: [] as $sns)
		<li>
			<a href="{{ $sns->auth_url }}" class="sl-login sl-login-{{ $sns->service }}" rel="nofollow">
				@include('_icon', ['service' => $sns->service])
				<span>{{ ['naver' => '네이버 아이디로 로그인', 'kakao' => '카카오 로그인', 'apple' => 'Apple로 계속하기'][$sns->service] ?? ($sociallogin_names[$sns->service] ?? ucfirst($sns->service)) . ' 계정으로 인증' }}</span>
			</a>
		</li>
	@endforeach
</ul>

@include('_footer')
