<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Unit;

use Rhymix\Framework\Storage;
use Rhymix\Framework\Template;
use Rhymix\Modules\Sociallogin\Api\SocialLogin;
use Rhymix\Modules\Sociallogin\Models\Config;
use Rhymix\Modules\Sociallogin\Models\User;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\Idp;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * 외부 레이아웃에 공개한 메소드. 이름과 반환값의 의미가 바뀌면 이미 배포된 레이아웃이 깨진다.
 */
class SocialLoginTest extends TestCase
{
	/** 버튼을 표시할 수 없는 상태에서는 모든 메소드가 같은 결론을 내야 한다. */
	public function testNothingIsAvailableWhenDisabled(): void
	{
		foreach ([['sns_login' => 'N'], ['sns_login' => null], ['sns_services' => []], ['sns_services' => ['facebook']]] as $config)
		{
			Fixture::config($config);
			$this->same([false, false, '', [], '', ''], [
				SocialLogin::isEnabled(), SocialLogin::isServiceEnabled('google'), SocialLogin::getLoginUrl('google'),
				SocialLogin::getServices(), SocialLogin::getButtons(), User::getSocialloginButtons(),
			], json_encode($config));
		}
	}

	public function testOnlyEnabledServicesAreAvailable(): void
	{
		Fixture::config(['sns_services' => ['google', 'kakao']]);
		$this->same(true, SocialLogin::isEnabled());
		$this->same(['google', 'kakao'], array_column(SocialLogin::getServices(), 'service'));
		foreach (['google' => true, 'kakao' => true, 'naver' => false, 'x' => false, 'Google' => false, '' => false] as $service => $expected)
		{
			$this->same($expected, SocialLogin::isServiceEnabled($service), "{$service}: 사용 여부");
			$this->same($expected, SocialLogin::getLoginUrl($service) !== '', "{$service}: 로그인 주소");
		}
	}

	/** 기본 버튼과 마찬가지로 설정 누락을 숨기지 않는다. */
	public function testServiceWithoutKeyIsStillShown(): void
	{
		Fixture::config(['sns_services' => ['google'], 'google_client_id' => '', 'google_client_secret' => '']);
		$this->same(true, SocialLogin::isServiceEnabled('google'));
	}

	public function testServiceListFormat(): void
	{
		foreach (SocialLogin::getServices() as $sns)
		{
			$this->same(['service', 'title', 'login_url', 'icon_url'], array_keys(get_object_vars($sns)));
			$this->same(SocialLogin::getLoginUrl($sns->service), $sns->login_url);
			$this->same($sns->service === 'oidc', $sns->icon_url !== '', "{$sns->service}: 아이콘은 OpenID Connect에만 있다");

			$this->ok(!str_contains($sns->login_url, '&amp;'), "{$sns->service}: 주소는 이스케이프하지 않은 원본이다");
			parse_str(parse_url($sns->login_url, PHP_URL_QUERY), $query);
			$this->same(['dispSocialloginConnectSns', $sns->service, 'login'], [$query['act'] ?? null, $query['service'] ?? null, $query['type'] ?? null]);
		}
		$this->same(6, count(SocialLogin::getServices()));
	}

	/** 이전 이름으로 호출하는 레이아웃에도 같은 버튼이 나와야 한다. */
	public function testDeprecatedButtonsMethodStillWorks(): void
	{
		foreach (['default', 'modern'] as $skin)
		{
			Fixture::config(['skin' => $skin, 'mskin' => $skin, 'sns_services' => ['google', 'kakao']]);
			$html = SocialLogin::getButtons();
			$this->same(2, substr_count($html, 'rel="nofollow"'), "{$skin}: 켜진 서비스만 표시한다");
			$this->ok($html !== SocialLogin::getButtons('signup'), "{$skin}: 가입용 문구로 바뀐다");
			$this->same($html, User::getSocialloginButtons(), "{$skin}: 로그인 버튼");
			$this->same(SocialLogin::getButtons('signup'), User::getSocialloginButtons('signup'), "{$skin}: 가입 버튼");
		}
	}

	/** 쿠키는 방문자가 바꿀 수 있으므로 사용 중인 서비스와 일치할 때만 표시한다. */
	public function testLastLoginLabel(): void
	{
		foreach (['modern' => 'class="sl-last-login"', 'default' => 'class="last_login"'] as $skin => $label)
		{
			Fixture::config(['skin' => $skin, 'mskin' => $skin, 'sns_services' => ['google', 'kakao']]);
			foreach (['kakao' => 1, 'naver' => 0, '' => 0, '"><script>' => 0] as $service => $expected)
			{
				$_COOKIE[Config::LAST_SERVICE_COOKIE] = $service;
				$this->same($expected ? $service : '', SocialLogin::getLastLoginService(), "{$skin}: 공개 메소드, 쿠키 값 '{$service}'");
				$html = SocialLogin::getButtons();
				$this->same($expected, substr_count($html, $label), "{$skin}: 쿠키 값 '{$service}'");
				$this->ok(!str_contains($html, '"><script>'), "{$skin}: 쿠키 값을 출력하지 않는다");
				$this->same(0, substr_count(SocialLogin::getButtons('signup'), $label), "{$skin}: 가입 버튼에는 표시하지 않는다");
			}
			$_COOKIE[Config::LAST_SERVICE_COOKIE] = 'kakao';
			$this->ok(preg_match('~service=kakao[^>]*>\s*<span ' . $label . '~', SocialLogin::getButtons()) === 1, "{$skin}: 해당 서비스의 버튼에 표시한다");
			Fixture::config(['sns_login' => 'N']);
			$this->same('', SocialLogin::getLastLoginService(), '소셜 로그인을 끈 경우');
			Fixture::config(['skin' => $skin, 'mskin' => $skin, 'use_last_login' => 'N']);
			$this->same(['', 0], [SocialLogin::getLastLoginService(), substr_count(SocialLogin::getButtons(), $label)], "{$skin}: 기록을 끄면 쿠키가 남아 있어도 바로 숨긴다");
			Fixture::config(['skin' => $skin, 'mskin' => $skin, 'sns_services' => ['google', 'kakao']]);
			unset($_COOKIE[Config::LAST_SERVICE_COOKIE]);
			$this->same('', SocialLogin::getLastLoginService(), '쿠키가 없는 경우');
			$this->ok(!str_contains(SocialLogin::getButtons(), $label), "{$skin}: 쿠키가 없으면 표시하지 않는다");
		}
	}

	/** 레이아웃 제작자용 문서(layout.md)에서 안내하는 방법. {class}는 공개 클래스의 전체 이름 */
	protected const LAYOUTS = [
		'blade.php' => <<<'TEMPLATE'
			@use('{class}', 'SocialLogin')
			@if (!$is_logged && class_exists(SocialLogin::class) && SocialLogin::isEnabled())
				@if (SocialLogin::isServiceEnabled('kakao'))
					<a href="{{ SocialLogin::getLoginUrl('kakao') }}" class="single">카카오</a>
				@endif
				@foreach (SocialLogin::getServices() as $sns)
					<a href="{{ $sns->login_url }}" class="list">{{ $sns->title }}</a>
				@endforeach
			@endif
			TEMPLATE,
		'html' => <<<'TEMPLATE'
			<div cond="!$is_logged && class_exists('{class}') && \{class}::isEnabled()">
				<a cond="\{class}::isServiceEnabled('kakao')" href="{\{class}::getLoginUrl('kakao')|escape}" class="single">카카오</a>
				{@ $sns_list = \{class}::getServices()}
				<a loop="$sns_list => $sns" href="{$sns->login_url|escape}" class="list">{$sns->title|escape}</a>
			</div>
			TEMPLATE,
	];

	protected function _render(string $extension, bool $is_logged = false, string $class = SocialLogin::class): string
	{
		$path = 'files/cache/sociallogin_test/';
		$name = 'layout_' . md5($class) . '.' . $extension;
		$this->ok(Storage::write(\RX_BASEDIR . $path . $name, str_replace('{class}', $class, self::LAYOUTS[$extension])), '템플릿을 저장해야 한다');
		$template = new Template($path, $name);
		$template->setVars(['is_logged' => $is_logged]);
		return $template->compile();
	}

	public function testLayoutShowsEnabledServices(): void
	{
		foreach (array_keys(self::LAYOUTS) as $extension)
		{
			Fixture::config(['sns_services' => ['google', 'kakao']]);
			$html = $this->_render($extension);
			$this->same([1, 2], [substr_count($html, 'class="single"'), substr_count($html, 'class="list"')], "{$extension}: 켜진 서비스만 표시한다");
			$this->ok(str_contains($html, 'href="' . escape(SocialLogin::getLoginUrl('kakao')) . '"'), "{$extension}: 주소를 한 번만 이스케이프한다");

			Fixture::config(['sns_services' => ['google']]);
			$html = $this->_render($extension);
			$this->same([0, 1], [substr_count($html, 'class="single"'), substr_count($html, 'class="list"')], "{$extension}: 꺼진 서비스는 숨긴다");
		}
	}

	public function testLayoutHidesButtonsWhenUnavailable(): void
	{
		foreach (array_keys(self::LAYOUTS) as $extension)
		{
			Fixture::config();
			$this->ok(!str_contains($this->_render($extension, true), '<a '), "{$extension}: 로그인한 회원에게는 숨긴다");
			$this->ok(!str_contains($this->_render($extension, false, 'Rhymix\Modules\Nomodule\Api\SocialLogin'), '<a '), "{$extension}: 모듈이 없어도 오류가 나지 않는다");
			Fixture::config(['sns_login' => 'N']);
			$this->ok(!str_contains($this->_render($extension), '<a '), "{$extension}: 소셜 로그인을 끄면 숨긴다");
		}
	}

	public function testLayoutEscapesProviderName(): void
	{
		$provider = (array)Idp::provider();
		$provider['name'] = '<b>A&B</b>';
		Fixture::config(['sns_services' => ['oidc'], 'oidc_providers' => ['oidc' => $provider]]);
		foreach (array_keys(self::LAYOUTS) as $extension)
		{
			$this->ok(str_contains($this->_render($extension), '>&lt;b&gt;A&amp;B&lt;/b&gt;</a>'), "{$extension}: 관리자가 입력한 이름을 이스케이프한다");
		}
	}
}
