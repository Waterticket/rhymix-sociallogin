<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Unit;

use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Drivers;
use Rhymix\Modules\Sociallogin\Install;
use Rhymix\Modules\Sociallogin\Models\Config;
use Rhymix\Modules\Sociallogin\Models\Service;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * 설정 기본값, 서비스 목록, 액션과 트리거 선언
 */
class ConfigTest extends TestCase
{
	public function testEmptyConfigIsSafe(): void
	{
		\ModuleController::getInstance()->insertModuleConfig('sociallogin', new \stdClass);
		Fixture::newRequest();
		$config = Base::getConfig();
		$this->same([[], 'N', 'N', 'default'], [$config->sns_services, $config->store_token, $config->verify_unverified_email, $config->skin]);
		$this->same(false, Config::isEnabled());
		$this->same([], Service::getList());
		foreach (Base::$default_services as $service)
		{
			$this->same(false, Base::getDriver($service)->isConfigured(), "{$service}: 키가 없으면 사용할 수 없다");
		}
	}

	public function testUnknownServicesAreIgnoredAndRejected(): void
	{
		Fixture::config(['sns_services' => ['facebook', 'google', 'oidc_removed', '../base']]);
		$this->same(['google'], Base::getConfig()->sns_services, '지원하지 않는 서비스는 설정에 남아 있어도 무시한다');
		foreach (['', 'base', 'Google', 'facebook', '../google', 'oidc_removed', "google\0"] as $service)
		{
			$this->rejects(fn() => Base::getDriver($service), null, json_encode($service));
		}
	}

	public function testDriverIsCreatedForEachService(): void
	{
		foreach (['google' => Drivers\Google::class, 'naver' => Drivers\Naver::class, 'kakao' => Drivers\Kakao::class,
			'twitter' => Drivers\Twitter::class, 'apple' => Drivers\Apple::class, 'oidc' => Drivers\Oidc::class] as $service => $class)
		{
			$driver = Base::getDriver($service);
			$this->same([$class, $service], [get_class($driver), $driver->getService()]);
			$this->ok($driver === Base::getDriver($service), "{$service}: 같은 인스턴스를 사용한다");
		}
	}

	/** OIDC는 제공자마다 다른 인스턴스를 사용해야 다른 제공자의 키로 인증하지 않는다. */
	public function testOidcProvidersDoNotShareDriver(): void
	{
		Fixture::config(['oidc_providers' => ['oidc_a' => ['client_id' => 'a'], 'oidc_b' => ['client_id' => 'b']]]);
		[$a, $b] = [Base::getDriver('oidc_a'), Base::getDriver('oidc_b')];
		$this->ok($a !== $b, '인스턴스가 달라야 한다');
		$this->same(['oidc_a', 'oidc_b'], [$a->getService(), $b->getService()]);
	}

	public function testServiceUsageKeepsOthersAndOrder(): void
	{
		$config = (object)['sns_services' => ['kakao', 'google'], 'oidc_providers' => ['oidc' => []]];
		Service::setEnabled($config, 'twitter', true);
		Service::setEnabled($config, 'oidc', true);
		$this->same(['twitter', 'google', 'kakao', 'oidc'], $config->sns_services);
		Service::setEnabled($config, 'google', true);
		Service::setEnabled($config, 'kakao', false);
		$this->same(['twitter', 'google', 'oidc'], $config->sns_services, '중복 없이 저장한다');
		Service::setEnabled($config, 'facebook', true);
		$this->same(['twitter', 'google', 'oidc'], $config->sns_services, '지원하지 않는 서비스는 켤 수 없다');
	}

	public function testEmailVerificationNeedsBothSettings(): void
	{
		foreach ([['Y', 'Y', true], ['Y', 'N', false], ['N', 'Y', false]] as [$module, $member, $expected])
		{
			Fixture::memberConfig(['enable_confirm' => $member]);
			Fixture::config(['verify_unverified_email' => $module]);
			$this->same($expected, Config::isEmailVerificationEnabled(), "모듈 {$module}, 회원 {$member}");
		}
	}

	public function testClearSessionRemovesSignupData(): void
	{
		$_SESSION = array_fill_keys(['sociallogin_driver_auth', 'sociallogin_auth', 'sociallogin_access_data', 'tmp_sociallogin_input_add_info',
			'sociallogin_current', 'sociallogin_pending_login', 'sociallogin_agreed', 'sociallogin_email_code'], 'x') + ['member_srl' => 0];
		Base::clearSession();
		$this->same(['member_srl' => 0], $_SESSION, 'SNS 정보만 지운다');
	}

	/** 콜백 주소가 드라이버와 등록 안내에서 다르면 SNS가 로그인을 거부한다. */
	public function testRegisteredUrlMatchesAuthUrl(): void
	{
		Fixture::startAuth('google');
		foreach (['google', 'naver', 'kakao', 'twitter'] as $service)
		{
			parse_str(parse_url(Base::getDriver($service)->createAuthUrl(), PHP_URL_QUERY), $query);
			$this->ok(in_array($query['redirect_uri'], Service::getUrlsToRegister($service), true), "{$service}: {$query['redirect_uri']}");
		}
	}

	public function testDeclaredActionsExistAndUsePost(): void
	{
		$actions = (array)\ModuleModel::getModuleActionXml('sociallogin')->action;
		$this->ok(count($actions) > 30, '액션을 읽어야 한다');
		foreach ($actions as $name => $action)
		{
			$this->ok(method_exists('Rhymix\\Modules\\Sociallogin\\' . $action->class_name, $name), "{$name}: 메서드가 있어야 한다");
			if (str_starts_with($name, 'proc') && !in_array($name, ['procSocialloginCallback', 'procSocialloginAppleNotification'], true))
			{
				$this->same(['POST', 'true'], [$action->method, $action->check_csrf], "{$name}: POST만 허용하고 CSRF를 검사한다");
			}
		}
	}

	public function testTriggerMethodsExist(): void
	{
		foreach ((new \ReflectionProperty(Install::class, '_insert_triggers'))->getValue() as $trigger)
		{
			$this->ok(method_exists('Rhymix\\Modules\\Sociallogin\\' . $trigger[2], $trigger[3]), "{$trigger[0]} → {$trigger[3]}");
		}
	}
}
