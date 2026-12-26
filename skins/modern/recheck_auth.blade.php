@include('_header')

<header class="sl-header">
	<h1>SNS 인증</h1>
	<p>본인 확인을 위해 연결된 SNS 계정으로 인증해 주세요.</p>
</header>
@include('_message')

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
