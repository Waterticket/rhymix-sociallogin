{{-- 레이아웃 등 외부 템플릿의 로그인 폼에 출력하는 소셜 로그인 버튼. PHP에서는 Api\SocialLogin::getButtons()로 호출 --}}
@load('css/modern.scss')
@php
	$is_signup = ($sns_button_type ?? 'login') === 'signup';
	// 네이버와 카카오는 가입 화면에서도 공식 로그인 버튼 문구를 사용
	$sns_labels = ['naver' => '네이버 아이디로 로그인', 'kakao' => '카카오 로그인', 'apple' => $is_signup ? 'Apple로 등록' : 'Apple로 로그인'];
@endphp
<div class="sl-modern sl-embed">
	<ul class="sl-login-list">
		@foreach (\Rhymix\Modules\Sociallogin\Models\Config::getUseSNSList() as $sns)
			<li>
				<a href="{{ $sns->auth_url }}" class="sl-login sl-login-{{ $sns->name }}" rel="nofollow">
					@if ($sns->is_last_login && !$is_signup)
						<span class="sl-last-login">최근 로그인</span>
					@endif
					@include('_icon', ['service' => $sns->name])
					<span>{{ $sns_labels[$sns->name] ?? $sns->title . ($is_signup ? ' 계정으로 가입' : ' 계정으로 로그인') }}</span>
				</a>
			</li>
		@endforeach
	</ul>
	@if ($privacy_policy_url = \Rhymix\Modules\Sociallogin\Base::getConfig()->privacy_policy_url)
		<p><a href="{{ $privacy_policy_url }}" class="sl-muted" target="_blank" rel="noopener noreferrer">개인정보 처리방침</a></p>
	@endif
</div>
