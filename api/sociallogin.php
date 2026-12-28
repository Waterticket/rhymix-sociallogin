<?php

namespace Rhymix\Modules\Sociallogin\Api;

use Mobile;
use Rhymix\Framework\Template;
use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Models\Config;

/**
 * 레이아웃, 스킨 등 모듈 외부에서 사용하는 공개 클래스
 *
 * 판단 조건은 바뀔 수 있지만 메소드 이름, 인자, 반환값의 의미는 바꾸지 말 것. 내부에서만 쓰는 기능은 Models에 추가
 */
class SocialLogin
{
	/**
	 * 소셜 로그인을 화면에 표시해도 되는지 확인. 방문자의 로그인 여부는 확인하지 않음
	 */
	public static function isEnabled(): bool
	{
		return (Base::getConfig()->sns_login ?? '') === 'Y' && Config::isEnabled();
	}

	/**
	 * 서비스의 로그인 버튼을 표시해도 되는지 확인. 지원하지 않는 서비스는 false
	 *
	 * 관리자가 설정 누락을 알 수 있도록, 켜진 서비스는 API 키가 없어도 true
	 */
	public static function isServiceEnabled(string $service): bool
	{
		return self::isEnabled() && in_array($service, Base::getConfig()->sns_services, true);
	}

	/**
	 * 로그인을 시작하는 주소. 이스케이프되지 않은 값이므로 HTML에 출력할 때 이스케이프해야 하며, 사용할 수 없는 서비스는 빈 문자열
	 */
	public static function getLoginUrl(string $service): string
	{
		return self::isServiceEnabled($service) ? Config::getAuthUrl($service, 'login', false) : '';
	}

	/**
	 * 로그인 버튼을 표시할 서비스 목록
	 *
	 * 모든 값은 이스케이프되지 않은 원본이므로 HTML에 출력할 때 이스케이프해야 함. title은 관리자가 입력한 값일 수 있음. icon_url은 OpenID Connect가 아니면 빈 문자열
	 *
	 * @return array<int, object{service: string, title: string, login_url: string, icon_url: string}>
	 */
	public static function getServices(): array
	{
		return self::isEnabled() ? array_values(array_map(fn($sns) => (object)[
			'service' => $sns->name,
			'title' => $sns->title,
			'login_url' => Config::getAuthUrl($sns->name, 'login', false),
			'icon_url' => $sns->icon_url,
		], Config::getUseSNSList('login'))) : [];
	}

	/**
	 * 이 브라우저에서 마지막으로 로그인한 서비스. 기록이 없거나, 기록하지 않도록 설정했거나, 비밀번호로 로그인했거나, 지금 사용할 수 없는 서비스면 빈 문자열
	 *
	 * 방문자가 바꿀 수 있는 쿠키 값이므로 화면 표시에만 사용할 것
	 */
	public static function getLastLoginService(): string
	{
		$service = Config::getLastLoginService();
		return self::isServiceEnabled($service) ? $service : '';
	}

	/**
	 * 기본 로그인 버튼의 HTML. 소셜 로그인을 표시할 수 없으면 빈 문자열
	 *
	 * 설정된 스킨의 _login_buttons 템플릿을 사용하고, 없으면 modern 스킨으로 대체
	 *
	 * @param string $type login 또는 signup (버튼 문구만 달라짐)
	 */
	public static function getButtons(string $type = 'login'): string
	{
		if (!self::isEnabled())
		{
			return '';
		}

		$config = Base::getConfig();
		$template = new Template('modules/sociallogin/' . (Mobile::isFromMobilePhone() ? 'm.skins/' . $config->mskin : 'skins/' . $config->skin), '_login_buttons');
		if (!$template->exists())
		{
			$template = new Template('modules/sociallogin/skins/modern', '_login_buttons');
		}
		$template->setVars(['sns_button_type' => $type]);
		return $template->compile();
	}
}
