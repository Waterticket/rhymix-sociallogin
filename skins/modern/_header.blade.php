@load('css/modern.scss')
@load('js/modern.js', 'body')
@php
	$sociallogin_names = ['twitter' => 'X', 'google' => 'Google', 'naver' => '네이버', 'kakao' => '카카오', 'apple' => 'Apple'];
	foreach (\Rhymix\Modules\Sociallogin\Models\OidcProvider::getList() as $sociallogin_service => $sociallogin_provider)
	{
		$sociallogin_names[$sociallogin_service] = \Rhymix\Modules\Sociallogin\Base::getServiceName($sociallogin_service);
	}
@endphp

<section class="sl-modern">
	@if ($is_logged && !empty($logged_info->menu_list) && (empty($member_srl) || $member_srl == $logged_info->member_srl))
		<nav class="sl-nav" aria-label="회원 메뉴">
			<ul>
				@foreach ($logged_info->menu_list as $menu_act => $menu_name)
					<li>
						<a href="{{ getUrl('', 'act', $menu_act, 'mid', $mid) }}" aria-current="page"|if="$menu_act === $act">{{ lang($menu_name) }}</a>
					</li>
				@endforeach
			</ul>
		</nav>
	@endif

	<div class="sl-card">
