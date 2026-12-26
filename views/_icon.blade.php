{{-- 서비스 로고. OpenID Connect를 새로 추가하는 경우에는 기본 아이콘을 표시 --}}
@if ($service)
	@include('../skins/modern/_icon', ['service' => $service])
@else
	<span class="sl-icon" aria-hidden="true"><img src="img/openid.svg" alt="" /></span>
@endif
