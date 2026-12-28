{{-- 레이아웃 등 외부 템플릿의 로그인 폼에 출력하는 소셜 로그인 버튼. PHP에서는 Api\SocialLogin::getButtons()로 호출 --}}
@load('css/default.css')
@php
	\Rhymix\Modules\Sociallogin\Models\OidcProvider::loadStylesheet();
@endphp
<ul class="sociallogin_login">
	@foreach (\Rhymix\Modules\Sociallogin\Models\Config::getUseSNSList() as $sns)
		@php
			$is_last_login = $sns->is_last_login && ($sns_button_type ?? 'login') !== 'signup';
		@endphp
		<li{!! $is_last_login ? ' class="has_last_login"' : '' !!}>
			<div class="sociallogin_{{ $sns->name }}{{ $sns->is_oidc ? ' sociallogin_oidc_button' : '' }}">
				<a class="loginBtn" href="{{ $sns->auth_url }}" rel="nofollow">
					@if ($is_last_login)<span class="last_login">최근 로그인</span>@endif
					<span class="icon">@if ($sns->is_oidc)<img src="{{ $sns->icon_url }}" alt="" referrerpolicy="no-referrer" />@endif</span><span class="buttonText">{{ $sns->name === 'naver' ? '네이버 아이디로 로그인' : (($sns_button_type ?? 'login') === 'signup' ? 'Sign up' : 'Sign in') . ' with ' . $sns->title }}</span>
				</a>
			</div>
		</li>
	@endforeach
</ul>
