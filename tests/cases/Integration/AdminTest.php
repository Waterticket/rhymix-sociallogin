<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Integration;

use Rhymix\Framework\DB;
use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Models\Config;
use Rhymix\Modules\Sociallogin\Models\Dashboard;
use Rhymix\Modules\Sociallogin\Models\OidcProvider;
use Rhymix\Modules\Sociallogin\Models\Service;
use Rhymix\Modules\Sociallogin\Tests\Lib\Clock;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\Idp;
use Rhymix\Modules\Sociallogin\Tests\Lib\MockHttp;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * 관리자 화면의 설정 저장, 연결 테스트, 데이터 정리
 */
class AdminTest extends TestCase
{
	protected const APPLE_DIR = \RX_BASEDIR . 'files/social/apple/';

	public function setUp(): void
	{
		parent::setUp();
		Fixture::loginAdmin();
	}

	public function tearDown(): void
	{
		foreach (array_merge(glob(self::APPLE_DIR . '*') ?: [], glob(\RX_BASEDIR . 'files/env/social_login/*') ?: []) as $file)
		{
			unlink($file);
		}
		parent::tearDown();
	}

	protected function _call(string $act, array $vars = [])
	{
		return Fixture::call('Admin', $act, $vars);
	}

	protected function _oidcInput(array $values = []): array
	{
		return $values + ['service' => 'oidc_new', 'is_new' => 'Y', 'name' => '회사', 'issuer' => Idp::ISSUER, 'client_id' => 'c', 'client_secret' => 'top-secret', 'use_pkce' => 'Y', 'icon_type' => 'upload'];
	}

	// ---- 서비스 저장 ----

	public function testAddServiceStaysDisabled(): void
	{
		Fixture::config(['sns_services' => ['kakao'], 'google_client_id' => '', 'google_client_secret' => '']);
		$this->rejects(fn() => $this->_call('procSocialloginAdminSaveService', ['service' => 'google', 'is_new' => 'Y', 'client_id' => 'new-id', 'client_secret' => ' ']), null, '시크릿 누락');
		$this->same('', Fixture::savedConfig()->google_client_id, '일부만 저장하지 않는다');

		$this->_call('procSocialloginAdminSaveService', ['service' => 'google', 'is_new' => 'Y', 'client_id' => ' new-id ', 'client_secret' => 'new-secret']);
		$config = Fixture::savedConfig();
		$this->same(['new-id', 'new-secret', ['kakao'], 'kakao-id'], [$config->google_client_id, $config->google_client_secret, $config->sns_services, $config->kakao_client_id], '꺼진 상태로 추가하고 다른 서비스는 유지한다');
		$this->same(null, \Context::get('client_secret') ?: null, '시크릿이 요청 값에 남아 화면에 노출되지 않는다');
	}

	public function testSaveServiceRejectsInvalidRequests(): void
	{
		foreach ([
			'이미 추가한 서비스' => ['service' => 'google', 'is_new' => 'Y'],
			'지원하지 않는 서비스' => ['service' => 'facebook'],
			'추가하지 않은 서비스 수정' => ['service' => 'oidc_none'],
			'서비스 없음' => [],
		] as $label => $vars)
		{
			$this->rejects(fn() => $this->_call('procSocialloginAdminSaveService', $vars + ['client_id' => 'x', 'client_secret' => 'x']), null, $label);
		}
		$this->same('google-id', Fixture::savedConfig()->google_client_id);
	}

	public function testSaveOidcProvider(): void
	{
		Idp::mock();
		$this->_call('procSocialloginAdminSaveService', $this->_oidcInput());
		$provider = (object)Fixture::savedConfig()->oidc_providers['oidc_new'];
		$this->ok(!str_contains(serialize(Fixture::savedConfig()), 'top-secret'), '시크릿을 암호화하여 저장한다');
		$this->same('top-secret', OidcProvider::getClientSecret($provider));
		$this->ok(isset(Fixture::savedConfig()->oidc_providers['oidc']), '다른 제공자를 유지한다');

		// 주소가 그대로이면 제공자에 장애가 있어도 다른 설정을 바꿀 수 있다
		\Rhymix\Framework\Cache::clearAll();
		MockHttp::on('GET', Idp::ISSUER . '/.well-known/openid-configuration', null);
		$this->_call('procSocialloginAdminSaveService', $this->_oidcInput(['is_new' => '', 'name' => '새 이름', 'client_secret' => '']));
		$provider = (object)Fixture::savedConfig()->oidc_providers['oidc_new'];
		$this->same(['새 이름', 'top-secret'], [$provider->name, OidcProvider::getClientSecret($provider)], '비워 둔 시크릿은 유지한다');

		$this->rejects(fn() => $this->_call('procSocialloginAdminSaveService', $this->_oidcInput(['service' => 'oidc_x'])), 'msg_oidc_discovery_failed', '연결할 수 없는 새 제공자');
	}

	public function testOidcRequiredFields(): void
	{
		Idp::mock();
		foreach (['issuer' => '', 'client_id' => '', 'client_secret' => '', 'icon_type' => 'x', 'icon_url' => '/files/icon.png'] as $name => $value)
		{
			$this->rejects(fn() => $this->_call('procSocialloginAdminSaveService', $this->_oidcInput([$name => $value])), null, "{$name}={$value}");
		}
		$this->ok(!isset(Fixture::savedConfig()->oidc_providers['oidc_new']), '저장하지 않는다');
	}

	/** 삭제한 제공자의 키를 다시 쓰면 기존 회원의 연결이 새 제공자의 다른 사람과 일치할 수 있다. */
	public function testDeletedOidcKeyIsNotReused(): void
	{
		Idp::mock();
		Fixture::link(Fixture::member(), 'oidc_new', 'user-1');
		$this->rejects(fn() => $this->_call('procSocialloginAdminSaveService', $this->_oidcInput()), 'msg_service_already_added', '회원이 연결된 키');
		DB::getInstance()->query('DELETE FROM `sociallogin`');
		$this->rejects(fn() => $this->_call('procSocialloginAdminSaveService', $this->_oidcInput()), 'msg_service_already_added', '예전에 사용한 키');

		$key = Service::getNewOidcKey();
		$this->ok(OidcProvider::isValidKey($key) && $key !== 'oidc_new', $key);
		$this->same($key, Service::getNewOidcKey(), '새로고침해도 안내한 Redirect URI가 바뀌지 않는다');
	}

	public function testDeleteService(): void
	{
		$member_srl = Fixture::member();
		Fixture::link($member_srl, 'google', 'google-1');
		$this->_call('procSocialloginAdminDeleteService', ['service' => 'google']);
		$this->_call('procSocialloginAdminDeleteService', ['service' => 'oidc']);
		$config = Fixture::savedConfig();
		$this->same(['', [], ['twitter', 'naver', 'kakao', 'apple']], [$config->google_client_secret, $config->oidc_providers, $config->sns_services]);
		$this->same(1, Fixture::count('sociallogin'), '회원의 연결 정보는 지우지 않는다');
		$this->rejects(fn() => $this->_call('procSocialloginAdminDeleteService', ['service' => 'google']), null, '이미 삭제한 서비스');
	}

	public function testServiceUsage(): void
	{
		Fixture::config(['sns_services' => ['google'], 'naver_client_secret' => '']);
		$save = fn($listed, $services) => $this->_call('procSocialloginAdminSaveServiceUsage', ['listed_services' => $listed, 'services' => $services]);
		$save(['google', 'kakao'], ['kakao' => 'Y']);
		$this->same(['kakao'], Fixture::savedConfig()->sns_services);
		$this->rejects(fn() => $save(['google', 'naver'], ['google' => 'Y', 'naver' => 'Y']), null, '키가 없는 서비스');
		$this->rejects(fn() => $save(['google', 'oidc_none'], ['google' => 'Y']), null, '그 사이에 삭제한 서비스');
		$this->rejects(fn() => $save('google', []), null, '잘못된 형식');
		$this->rejects(fn() => $this->_call('procSocialloginAdminToggleService', ['service' => 'naver', 'enabled' => 'Y']), 'msg_service_not_configured');
		$this->same(['kakao'], Fixture::savedConfig()->sns_services, '실패하면 하나도 저장하지 않는다');
		$this->_call('procSocialloginAdminToggleService', ['service' => 'google', 'enabled' => 'Y']);
		$this->same(['google', 'kakao'], Fixture::savedConfig()->sns_services);
	}

	public function testPrivacyPolicyUrl(): void
	{
		$save = fn(string $url) => $this->_call('procSocialloginAdminSetting', array_diff_key(Fixture::CONFIG, ['sns_services' => 1]) + ['privacy_policy_url' => $url, 'verify_unverified_email' => 'Y', 'layout_srl' => 0, 'mlayout_srl' => 0, 'store_token' => 'N']);
		foreach (['javascript:alert(1)', '//evil.test', '/a"onclick="x', 'privacy', "/a\nb"] as $url)
		{
			$this->rejects(fn() => $save($url), 'msg_invalid_privacy_policy_url', json_encode($url));
		}
		foreach (['', '/privacy', 'https://a.test/privacy'] as $url)
		{
			$save($url);
			$this->same([$url, 'N'], [Fixture::savedConfig()->privacy_policy_url, Fixture::savedConfig()->verify_unverified_email], '회원 모듈의 메일 인증이 꺼져 있으면 이메일 확인을 켤 수 없다');
		}
		// 코어는 비워 둔 항목을 요청에 포함하지 않는다
		$this->_call('procSocialloginAdminSetting');
		$this->same(['', 'N'], [Fixture::savedConfig()->privacy_policy_url, Fixture::savedConfig()->verify_unverified_email], '모두 비우고 저장');
		$this->same(['google-secret', Fixture::CONFIG['sns_services']], [Fixture::savedConfig()->google_client_secret, Fixture::savedConfig()->sns_services], '서비스 설정은 유지한다');
	}

	/** 기본값이 켜짐이므로, 꺼진 스위치가 요청에 없어도 꺼진 상태로 저장되어야 한다. */
	public function testLastLoginSetting(): void
	{
		$this->same('Y', Base::getConfig()->use_last_login, '기본값');
		foreach (['N' => [], 'Y' => ['use_last_login' => 'Y']] as $expected => $vars)
		{
			$this->_call('procSocialloginAdminSetting', ['sns_login' => 'Y'] + $vars);
			$this->same($expected, Fixture::savedConfig()->use_last_login);
			Fixture::newRequest();
			$this->same($expected, Base::getConfig()->use_last_login);
		}
	}

	/** Google 서비스를 꺼도 One Tap 설정은 유지되지만, 한 번 끄면 Google을 켜기 전까지 다시 켤 수 없다. */
	public function testGoogleOneTapNeedsGoogle(): void
	{
		$save = function(string $value) {
			$this->_call('procSocialloginAdminSetting', ['sns_login' => 'Y'] + ($value === 'Y' ? ['use_google_one_tap' => 'Y'] : []));
			return Fixture::savedConfig()->use_google_one_tap;
		};
		$this->same('N', Base::getConfig()->use_google_one_tap, '기본값');
		Fixture::config(['sns_services' => ['naver']]);
		$this->same('N', $save('Y'), 'Google이 꺼져 있으면 켤 수 없다');

		foreach (['끄기' => ['procSocialloginAdminToggleService', ['service' => 'google', 'enabled' => 'N']], '삭제' => ['procSocialloginAdminDeleteService', ['service' => 'google']]] as $label => [$act, $vars])
		{
			Fixture::config();
			$this->same('Y', $save('Y'), "{$label}: Google이 켜져 있으면 켤 수 있다");
			$this->_call($act, $vars);
			$this->same('Y', Fixture::savedConfig()->use_google_one_tap, "{$label}: 설정은 유지한다");
			Fixture::newRequest();
			$this->same(false, Config::isGoogleOneTapAvailable(), "{$label}: 표시하지 않는다");
			$this->same('Y', $save('Y'), "{$label}: 다른 설정을 저장해도 유지한다");
			$this->same('N', $save('N'), "{$label}: 끌 수 있다");
			$this->same('N', $save('Y'), "{$label}: 다시 켤 수 없다");
		}
	}

	// ---- 설치 가이드 ----

	public function testSetupGuideState(): void
	{
		$no_keys = array_fill_keys(['google_client_id', 'google_client_secret', 'naver_client_id', 'naver_client_secret', 'kakao_client_id', 'kakao_client_secret', 'twitter_client_id', 'twitter_client_secret'], '') + ['oidc_providers' => []];
		$state = function(array $config) {
			Fixture::config($config);
			$guide = Service::getSetupGuide();
			return [$guide->default_step, $guide->is_test_done, $guide->is_buttons_done, $guide->is_hidden];
		};
		$this->same(['register', false, false, false], $state(['sns_services' => [], 'sns_login' => 'N'] + $no_keys), '처음 설치한 상태');
		$this->same(['register', false, false, false], $state(['sns_services' => ['google']] + $no_keys), '키가 없는 서비스만 켠 상태');
		$this->same([false, true], [Service::getSetupGuide()->has_configured_service, Service::getSetupGuide()->has_enabled_service]);
		$this->same(['test', false, false, false], $state(['sns_services' => []]), '키만 입력한 상태');
		$this->same(['test', false, false, false], $state([]), '서비스를 켜도 직접 완료하기 전에는 넘어가지 않는다');
		$this->same(['test', false, false, false], $state(['sns_login' => 'N']), '서비스를 켰지만 소셜 로그인을 끈 상태');
		$this->same([true, false], [Service::getSetupGuide()->has_enabled_service, Service::getSetupGuide()->is_sns_login_enabled]);

		$this->same(['buttons', true, false, false], $state(['setup_guide_done_steps' => ['test']]), '테스트 완료');
		$this->same(['test', false, true, false], $state(['setup_guide_done_steps' => ['buttons']]), '버튼만 확인한 상태');
		$this->same(['launch', true, true, false], $state(['setup_guide_done_steps' => ['buttons', 'test']]), '모두 완료');
		$this->same(['register', true, true, false], $state(['sns_services' => [], 'setup_guide_done_steps' => ['test', 'buttons']] + $no_keys), '완료한 뒤 서비스를 모두 삭제한 상태');
		foreach ([null, 'test', ['launch', 'x']] as $value)
		{
			$this->same(['test', false, false, false], $state(['setup_guide_done_steps' => $value]), '잘못된 값: ' . json_encode($value));
		}

		Fixture::link(Fixture::member(), 'google', 'google-1');
		$this->same(true, $state([])[3], '이미 이용 중인 사이트에서는 완료 표시가 없어도 숨긴다');
		$this->same(false, $state(['sns_login' => 'N'])[3], '소셜 로그인이 꺼져 있으면 표시한다');
		$this->same(false, $state(['sns_services' => ['google'], 'google_client_secret' => ''])[3], '키가 있는 서비스가 모두 꺼져 있으면 표시한다');
		$this->same(false, $state(['hide_setup_guide' => 'N'])[3], '직접 펼친 상태가 우선한다');
		$this->same(true, $state(['sns_services' => [], 'hide_setup_guide' => 'Y'])[3], '직접 숨긴 상태가 우선한다');
	}

	public function testCompleteSetupStep(): void
	{
		$before = (array)Fixture::savedConfig();
		foreach ([['buttons', 'Y', ['buttons']], ['test', null, ['buttons', 'test']], ['test', 'Y', ['buttons', 'test']], ['buttons', 'N', ['test']], ['buttons', 'N', ['test']], ['buttons', 'Y', ['test', 'buttons']], ['test', 'N', []], ['test', 'N', []], ['buttons', 'Y', ['buttons']], ['test', 'N', []], ['test', 'Y', ['test']], ['buttons', 'Y', ['test', 'buttons']]] as [$step, $done, $expected])
		{
			$response = $this->_call('procSocialloginAdminCompleteSetupStep', ['step' => $step, 'done' => $done]);
			$this->same([$step, $done !== 'N'], [$response->get('step'), $response->get('done')]);
			$this->same([], array_merge(array_diff($expected, Fixture::savedConfig()->setup_guide_done_steps), array_diff(Fixture::savedConfig()->setup_guide_done_steps, $expected)), "{$step}: {$done}");
			$this->same(count($expected), count(Fixture::savedConfig()->setup_guide_done_steps), '중복 없이 저장한다');
			$this->same(json_encode(Fixture::savedConfig()->setup_guide_done_steps), json_encode($response->get('done_steps')), '화면에 표시할 완료 단계');
			$this->ok(array_is_list($response->get('done_steps')), '스크립트에서 배열로 받는다');
		}
		foreach (['register', 'launch', 'invalid', '', null, ['test']] as $step)
		{
			$this->rejects(fn() => $this->_call('procSocialloginAdminCompleteSetupStep', ['step' => $step, 'done' => 'N']), null, json_encode($step));
		}
		$after = (array)Fixture::savedConfig();
		foreach ($before as $name => $value)
		{
			$this->same($value, $after[$name], "{$name}: 다른 설정은 유지한다");
		}

		$this->_call('procSocialloginAdminSetting', ['sns_login' => 'Y']);
		$this->_call('procSocialloginAdminToggleSetupGuide', ['hide' => 'Y']);
		$this->_call('procSocialloginAdminToggleService', ['service' => 'google', 'enabled' => 'N']);
		$this->same(['test', 'buttons'], Service::getDoneSetupSteps(), '다른 설정을 저장해도 유지한다');

		foreach (['dispSocialloginAdminDashboard' => 'dispSocialloginAdminDashboard', 'dispSocialloginAdminSetting' => 'dispSocialloginAdminSetting', 'dispMemberAdminConfig' => 'dispSocialloginAdminSettingApi', 'https://evil.test' => 'dispSocialloginAdminSettingApi'] as $return_act => $expected)
		{
			parse_str(parse_url($this->_call('procSocialloginAdminCompleteSetupStep', ['step' => 'test', 'return_act' => $return_act])->getRedirectUrl(), PHP_URL_QUERY), $query);
			$this->same(['module' => 'admin', 'act' => $expected], $query, $return_act);
		}
	}

	public function testToggleSetupGuide(): void
	{
		$before = (array)Fixture::savedConfig();
		foreach (['Y' => 'Y', 'N' => 'N', '' => 'N', 'x' => 'N'] as $value => $expected)
		{
			$response = $this->_call('procSocialloginAdminToggleSetupGuide', ['hide' => $value]);
			$this->same([$expected, $expected === 'Y'], [Fixture::savedConfig()->hide_setup_guide, $response->get('hidden')], "hide={$value}");
		}
		$after = (array)Fixture::savedConfig();
		foreach ($before as $name => $value)
		{
			$this->same($value, $after[$name], "{$name}: 다른 설정은 유지한다");
		}

		$this->_call('procSocialloginAdminToggleSetupGuide', ['hide' => 'Y']);
		$this->_call('procSocialloginAdminSetting', ['sns_login' => 'Y']);
		$this->same('Y', Fixture::savedConfig()->hide_setup_guide, '모듈 설정을 저장해도 유지한다');

		foreach (['dispSocialloginAdminDashboard' => 'dispSocialloginAdminDashboard', 'dispSocialloginAdminSetting' => 'dispSocialloginAdminSetting', 'dispSocialloginAdminSettingApi' => 'dispSocialloginAdminSettingApi', 'dispMemberAdminConfig' => 'dispSocialloginAdminSettingApi', 'https://evil.test' => 'dispSocialloginAdminSettingApi'] as $return_act => $expected)
		{
			parse_str(parse_url($this->_call('procSocialloginAdminToggleSetupGuide', ['hide' => 'Y', 'return_act' => $return_act])->getRedirectUrl(), PHP_URL_QUERY), $query);
			$this->same(['module' => 'admin', 'act' => $expected], $query, $return_act);
		}
	}

	// ---- 연결 테스트 ----

	/** 연결 테스트는 관리자 계정이나 회원 정보에 아무 영향도 주지 않아야 한다. */
	public function testConnectionTestChangesNothing(): void
	{
		Fixture::config(['sns_services' => []]);
		$admin_srl = \Rhymix\Framework\Session::getMemberSrl();
		$this->ok(str_starts_with($this->_call('procSocialloginAdminStartTest', ['service' => 'google'])->getRedirectUrl(), 'https://accounts.google.com/'), '꺼진 서비스도 테스트할 수 있다');
		$this->same('test', $_SESSION['sociallogin_auth']['type']);

		Fixture::google(['sub' => '123456789', 'email' => 'secret@test.invalid'], 'test');
		$result = $_SESSION['sociallogin_test_result'];
		$this->same(['', '1234****', 'se***@test.invalid'], [$result['failed_step'], $result['profile']['id'], $result['profile']['email']], '개인정보는 일부만 표시한다');
		$this->same([0, 0, $admin_srl], [Fixture::memberCount(), Fixture::count('sociallogin'), \Rhymix\Framework\Session::getMemberSrl()]);
		$this->same([], MockHttp::sent('https://oauth2.googleapis.com/revoke'), '기존 연결이 끊기지 않도록 토큰을 파기하지 않는다');
		$this->ok(!isset($_SESSION['sociallogin_auth']) && empty($_SESSION['sociallogin_driver_auth']['google']), '세션을 정리한다');

		Fixture::google(['sub' => ''], 'test');
		$this->same('profile', $_SESSION['sociallogin_test_result']['failed_step']);
	}

	public function testConnectionTestNeedsAdmin(): void
	{
		Fixture::login(Fixture::member());
		$this->rejects(fn() => Fixture::google([], 'test'));
		$this->ok(!isset($_SESSION['sociallogin_test_result']) && !isset($_SESSION['sociallogin_auth']), '결과를 남기지 않는다');
	}

	public function testCheckService(): void
	{
		MockHttp::on('POST', 'https://oauth2.googleapis.com/token', MockHttp::response(401, ['error' => 'invalid_client', 'error_description' => 'Unauthorized']));
		$response = $this->_call('procSocialloginAdminCheckService', ['service' => 'google']);
		$this->same(['invalid', 'invalid_client / Unauthorized'], [$response->get('status'), $response->get('detail')]);
		$this->rejects(fn() => $this->_call('procSocialloginAdminCheckService', ['service' => 'apple']), 'msg_service_not_configured');
	}

	// ---- Apple 키 파일 ----

	public function testAppleKeyFileMove(): void
	{
		$this->rejects(fn() => $this->_call('procSocialloginAdminMoveAppleFile'), 'msg_apple_file_not_exposed');
		\Rhymix\Framework\Storage::write(self::APPLE_DIR . 'key.p8', 'KEY');
		Fixture::config(['apple_file_path' => self::APPLE_DIR . 'key.p8']);
		$this->_call('procSocialloginAdminMoveAppleFile');
		$path = Fixture::savedConfig()->apple_file_path;
		$this->ok(str_starts_with($path, \RX_BASEDIR . 'files/env/social_login/'), $path);
		$this->same(['KEY', '0600', false], [file_get_contents($path), substr(sprintf('%o', fileperms($path)), -4), is_file(self::APPLE_DIR . 'key.p8')]);
	}

	public function testAppleKeyExposureCheck(): void
	{
		$this->rejects(fn() => $this->_call('procSocialloginAdminCheckAppleFile'), null, '키 파일 없음');
		\Rhymix\Framework\Storage::write(self::APPLE_DIR . 'key.p8', 'SECRET-KEY');
		Fixture::config(['apple_file_path' => self::APPLE_DIR . 'key.p8']);
		$response = $this->_call('procSocialloginAdminCheckAppleFile');
		$file = self::APPLE_DIR . 'access-check-' . $response->get('token') . '.p8';
		$this->ok(is_file($file) && !str_contains(file_get_contents($file), 'SECRET') && !str_contains($response->get('url'), 'key.p8'), '실제 키의 내용과 주소를 보내지 않는다');

		foreach (['../key', '../../config/config.php', str_repeat('a', 31), str_repeat('a', 32) . "\n"] as $token)
		{
			$this->rejects(fn() => $this->_call('procSocialloginAdminCheckAppleFile', ['finished_token' => $token]), null, json_encode($token));
		}
		$this->_call('procSocialloginAdminCheckAppleFile', ['finished_token' => $response->get('token')]);
		$this->same([false, true], [is_file($file), is_file(self::APPLE_DIR . 'key.p8')], '확인용 파일만 지운다');
	}

	/** 업로드하지 않은 서버의 파일 경로를 키로 저장할 수 없어야 한다. */
	public function testAppleKeyMustBeUploaded(): void
	{
		$input = ['service' => 'apple', 'is_new' => '', 'client_id' => 'c', 'team_id' => 't', 'file_key' => 'k'];
		$this->rejects(fn() => $this->_call('procSocialloginAdminSaveService', $input), 'msg_apple_file_required');
		$this->rejects(fn() => $this->_call('procSocialloginAdminSaveService', $input + ['apple_file' => ['error' => UPLOAD_ERR_OK, 'tmp_name' => \RX_BASEDIR . 'files/config/config.php']]), 'msg_apple_invalid_file');
		$this->ok(empty(Fixture::savedConfig()->apple_file_path), '저장하지 않는다');
	}

	// ---- 데이터 정리 ----

	public function testDeleteUnneededData(): void
	{
		$member_srl = Fixture::member();
		Fixture::link($member_srl, 'naver', 'n', true, ['email' => 'a@test.invalid', 'profile_url' => 'https://blog.naver.com/a', 'access_token' => 't']);
		Fixture::link($member_srl, 'twitter', 'x', true, ['profile_url' => 'https://x.com/user', 'access_token' => 't']);
		$this->rejects(fn() => $this->_call('procSocialloginAdminDeleteUnneededData'), 'msg_confirm_delete_unneeded_data');
		$this->same(1, Fixture::count('sociallogin', "email <> ''"), '확인하지 않으면 지우지 않는다');

		$rows = fn() => array_map(fn($row) => [$row->service, $row->service_id, strval($row->email), strval($row->profile_url), strval($row->access_token)], Fixture::rows('SELECT * FROM sociallogin ORDER BY service'));
		Fixture::config(['store_token' => 'Y']);
		$this->_call('procSocialloginAdminDeleteUnneededData', ['confirm_delete' => 'Y']);
		$this->same([['naver', 'n', '', '', 't'], ['twitter', 'x', '', 'https://x.com/user', 't']], $rows(), '토큰을 보관하는 설정이면 토큰은 남긴다');
		Fixture::config(['store_token' => 'N']);
		$this->_call('procSocialloginAdminDeleteUnneededData', ['confirm_delete' => 'Y']);
		$this->same([['naver', 'n', '', '', ''], ['twitter', 'x', '', 'https://x.com/user', '']], $rows(), '연결은 유지한다');
	}

	public function testListScreens(): void
	{
		$member_srl = Fixture::member(['nick_name' => '검색대상']);
		Fixture::link($member_srl, 'google', 'google-1');
		Fixture::login(null);
		Fixture::google();
		Fixture::loginAdmin();
		$this->_call('dispSocialloginAdminSnsList', ['search_target' => 'nick_name', 'search_keyword' => '검색']);
		$this->same(1, count(\Context::get('sns_list')));
		$this->same(['google'], \Context::get('service_list'));
		foreach ([[$member_srl, 'google', 1], [$member_srl, 'naver', 0], [$member_srl + 1, '', 0], ['abc', '', 0], ['', 'google', 1]] as [$keyword, $service, $count])
		{
			$this->_call('dispSocialloginAdminSnsList', ['search_target' => 'member_srl', 'search_keyword' => $keyword, 'service' => $service]);
			$this->same($count, count(\Context::get('sns_list') ?: []), "회원번호 '$keyword', 서비스 '$service'");
		}
		$this->_call('dispSocialloginAdminLogRecord', ['search_category' => 'login']);
		$this->same(1, count(\Context::get('log_record_list')));

		// 허용한 검색 항목이 아니면 쿼리 인자로 전달되지 않아야 한다
		$this->_call('dispSocialloginAdminSnsList', ['search_target' => 'service', 'search_keyword' => "' OR 1=1 --"]);
		$this->same(1, count(\Context::get('sns_list')));

		$list = Service::getList();
		$this->same([1, true], [$list['google']->member_count, $list['google']->is_enabled]);
		$this->ok(!Base::getDriver('apple')->isConfigured() && !$list['apple']->is_configured, '키가 없는 서비스를 구분한다');
	}

	public function testMigrationNeedsSourceTable(): void
	{
		$this->rejects(fn() => $this->_call('procSocialloginAdminMigration'), 'msg_not_exists_table_socialxe');
	}

	public function testLogRecordFilters(): void
	{
		$member_srl = Fixture::member(['nick_name' => '검색대상']);
		foreach ([
			[0, 'login', null, null, null, '결과 없음'],
			[99999999, 'delete_member', null, 'success', null, '탈퇴한 회원'],
			[0, 'login', 'naver', 'error', 'token_error', '비회원 오류'],
			[0, 'login', 'google', 'cancel', 'access_denied', '비회원 취소'],
			[$member_srl, 'login', 'google', 'success', null, '회원'],
		] as $row)
		{
			DB::getInstance()->query("INSERT INTO `sociallogin_logs` (member_srl, category, service, result, error_code, content, ipaddress, regdate) VALUES (?, ?, ?, ?, ?, ?, '127.0.0.1', ?)", array_merge($row, [date('Y-m-d H:i:s')]));
		}

		$list = function(array $vars) {
			$this->_call('dispSocialloginAdminLogRecord', $vars);
			$rows = array_values(\Context::get('log_record_list') ?: []);
			$this->same(count($rows), (int)\Context::get('total_count'), '전체 개수 ' . json_encode($vars));
			return array_column($rows, 'content');
		};
		$all = ['회원', '비회원 취소', '비회원 오류', '탈퇴한 회원', '결과 없음'];
		$this->same($all, $list([]), '비회원과 탈퇴한 회원의 기록도 최신순으로 표시한다');
		// 화면을 출력하는 동안 PHP 경고가 발생하면 실패한다
		\Rhymix\Modules\Sociallogin\Controllers\Admin::getInstance()->init();
		$list(['act' => 'dispSocialloginAdminLogRecord']);
		$html = (new \Rhymix\Framework\Template(\RX_BASEDIR . 'modules/sociallogin/views', 'log_record'))->compile();
		$this->ok(preg_match('!<td>-</td>\s*<td>\s*-\s*</td>\s*<td class="is-wide">결과 없음</td>!', $html) === 1, '서비스와 결과가 없는 기록');
		$this->same(['google', 'naver'], array_column(executeQueryArray('sociallogin.getLogServices')->data, 'service'), 'NULL은 쿼리에서 제외한다');
		$this->same([['google', 'naver'], ['success', 'cancel', 'error']], [\Context::get('log_service_list'), \Context::get('log_result_list')]);
		foreach ([
			[['search_service' => 'google'], ['회원', '비회원 취소']],
			[['search_result' => 'success'], ['회원', '탈퇴한 회원']],
			[['search_service' => 'google', 'search_result' => 'cancel'], ['비회원 취소']],
			[['search_service' => 'naver', 'search_category' => 'delete_member'], []],
			[['search_target' => 'nick_name', 'search_keyword' => '검색'], ['회원']],
			[['search_result' => 'cancel', 'search_target' => 'nick_name', 'search_keyword' => '검색'], []],
			[['search_target' => 'content', 'search_keyword' => '비회원'], ['비회원 취소', '비회원 오류']],
		] as [$vars, $expected])
		{
			$this->same($expected, $list($vars), json_encode($vars, JSON_UNESCAPED_UNICODE));
		}
		foreach (["' OR 1=1 --", 'facebook', ['google']] as $value)
		{
			$this->same($all, $list(['search_category' => $value, 'search_service' => $value, 'search_result' => $value]), '목록에 없는 값은 무시한다');
			$this->same(['', '', ''], [\Context::get('search_category'), \Context::get('search_service'), \Context::get('search_result')]);
		}
	}

	/** 조건이 빠진 삭제 쿼리는 모든 기록을 지우므로, 잘못된 번호는 실행하기 전에 거부해야 한다. */
	public function testDeleteLogRecord(): void
	{
		foreach (['a', 'b', 'c'] as $content)
		{
			DB::getInstance()->query("INSERT INTO `sociallogin_logs` (category, content, ipaddress, regdate) VALUES ('login', ?, '127.0.0.1', '2026-01-01 00:00:00')", [$content]);
		}
		$contents = fn() => array_column(Fixture::rows('SELECT content FROM sociallogin_logs ORDER BY log_srl'), 'content');
		$log_srl = Fixture::rows("SELECT log_srl FROM sociallogin_logs WHERE content = 'b'")[0]->log_srl;

		foreach ([[], ['log_srl' => ''], ['log_srl' => '0'], ['log_srl' => '-1'], ['log_srl' => 'ALL'], ['log_srl' => 'abc'], ['log_srl' => $log_srl . ' OR 1=1'], ['log_srl' => $log_srl . "\n"],
			['log_srl' => '1.5'], ['log_srl' => str_repeat('9', 30)], ['log_srl' => ['all']], ['log_srl' => [$log_srl]], ['date_srl' => 'all'], ['date_srl' => '20260101000000']] as $vars)
		{
			$this->rejects(fn() => $this->_call('procSocialloginAdminDeleteLogRecord', $vars), 'msg_invalid_request', json_encode($vars));
			$this->same(['a', 'b', 'c'], $contents(), json_encode($vars));
		}

		$this->_call('procSocialloginAdminDeleteLogRecord', ['log_srl' => strval($log_srl)]);
		$this->same(['a', 'c'], $contents(), '시각이 같은 다른 기록은 지우지 않는다');
		$this->_call('procSocialloginAdminDeleteLogRecord', ['log_srl' => strval($log_srl)]);
		$this->same(['a', 'c'], $contents(), '이미 지운 기록');
		$this->_call('procSocialloginAdminDeleteLogRecord', ['log_srl' => 'all']);
		$this->same([], $contents(), '모두 삭제');
	}

	public function testDropLegacyLogTable(): void
	{
		$db = DB::getInstance();
		foreach (['dispSocialloginAdminDashboard' => 'dispSocialloginAdminDashboard', 'dispSocialloginAdminLogRecord' => 'dispSocialloginAdminLogRecord', 'dispSocialloginAdminServiceForm' => 'dispSocialloginAdminSetting', 'https://evil.test/' => 'dispSocialloginAdminSetting', '' => 'dispSocialloginAdminSetting'] as $return_act => $expected)
		{
			Fixture::legacyLogTable();
			$db->query("INSERT INTO `sociallogin_logs` (category, content, ipaddress, regdate) VALUES ('login', '새 기록', '127.0.0.1', '2026-01-01 00:00:00')");
			$count = Fixture::count('sociallogin_logs');
			foreach (['예전 인증 기록 테이블을 삭제했습니다.', '삭제할 예전 인증 기록 테이블이 없습니다.'] as $message)
			{
				$controller = $this->_call('procSocialloginAdminDropLegacyLogTable', ['return_act' => $return_act]);
				$this->same([false, $count], [$db->isTableExists('sociallogin_log'), Fixture::count('sociallogin_logs')], '새 테이블은 그대로 둔다');
				$this->same($message, lang($controller->getMessage()));
				$this->ok(str_ends_with($controller->getRedirectUrl(), 'act=' . $expected), "{$return_act}: " . $controller->getRedirectUrl());
			}
		}
		$this->_call('procSocialloginAdminDropLegacyLogTable', ['return_act' => ['dispSocialloginAdminLogRecord']]);
	}

	// ---- 대시보드 ----

	/** 인증 기록을 $count개 저장한다. $age는 지금부터 지난 시간(초)이다. */
	protected function _log(int $count, string $category, ?string $service, ?string $result = null, ?string $error_code = null, int $age = 60, string $act = 'procSocialloginCallback'): void
	{
		for ($i = 0; $i < $count; $i++)
		{
			DB::getInstance()->query("INSERT INTO `sociallogin_logs` (category, service, result, error_code, content, act, ipaddress, regdate) VALUES (?, ?, ?, ?, '', ?, '127.0.0.1', ?)",
				[$category, $service, $result, $error_code, $category === 'auth_request' ? 'dispSocialloginConnectSns' : $act, date('Y-m-d H:i:s', Clock::time() - $age)]);
		}
	}

	/** 화면을 출력한다. 출력하는 동안 PHP 경고가 발생하면 실패한다. */
	protected function _dashboard(array $vars = []): string
	{
		\Rhymix\Modules\Sociallogin\Controllers\Admin::getInstance()->init();
		// 캐시를 사용하지 않는 사이트에서도 코어는 한 요청 안에서 값을 보관하므로, 새 요청처럼 비운다
		if (\Rhymix\Framework\Cache::getDriverName() === 'dummy')
		{
			\Rhymix\Framework\Cache::getDriverInstance()->data = [];
		}
		$this->_call('dispSocialloginAdminDashboard', $vars + ['act' => 'dispSocialloginAdminDashboard']);
		$html = (new \Rhymix\Framework\Template(\RX_BASEDIR . 'modules/sociallogin/views', 'dashboard'))->compile();
		$this->ok(!preg_match('/<[^>]+\sstyle\s*=|<script|\son\w+\s*=\s*"/i', $html), '인라인 스타일과 스크립트가 없어야 한다');
		return $html;
	}

	/** @return array<string, string> 점검 항목의 이름과 상태 */
	protected function _checks(): array
	{
		return array_column(\Context::get('checks'), 'state', 'name');
	}

	public function testDashboardWithoutData(): void
	{
		Fixture::config(['sns_services' => [], 'oidc_providers' => []] + array_fill_keys(['google_client_id', 'google_client_secret', 'naver_client_id', 'naver_client_secret', 'kakao_client_id', 'kakao_client_secret', 'twitter_client_id', 'twitter_client_secret'], ''));
		$html = $this->_dashboard();
		$summary = \Context::get('summary');
		$this->same(['7d', 0, 0, 0, 0, null, null, [], [], []], [$summary->period, $summary->total_members, $summary->new_members, $summary->auth_requests, $summary->completed_count, $summary->success_rate, $summary->drop_rate, $summary->services, $summary->top_errors, $summary->members]);
		foreach (['아직 추가한 서비스가 없습니다.', '기간 내에 완료된 인증이 없습니다.', '기간 내에 발생한 오류나 취소가 없습니다.', '아직 연결된 SNS 계정이 없습니다.', '기간 내 요청 없음'] as $message)
		{
			$this->ok(str_contains($html, $message), $message);
		}

		// 기록이 없는 서비스
		Fixture::config();
		$this->ok(str_contains($this->_dashboard(), '기간 내 이력 없음'), '서비스는 있지만 기록이 없다');
		$this->same(['idle'], array_values(array_unique(array_column(\Context::get('summary')->services, 'status'))));
	}

	public function testDashboardSummary(): void
	{
		Fixture::config(['sns_services' => ['google', 'naver', 'kakao']]);
		$old = date('YmdHis', time() - 86400 * 400);
		$member_srl = Fixture::member(['regdate' => $old]);
		Fixture::link($member_srl, 'google', 'g-1');
		Fixture::link($member_srl, 'naver', 'n-1', false);
		Fixture::link(Fixture::member(['regdate' => date('YmdHis', time() - 86400 * 3)]), 'google', 'g-2');
		// 예전의 게시물 전송 설정(linkage)은 가입 방식과 관계없다
		Fixture::link(Fixture::member(['regdate' => $old]), 'google', 'g-3', true, ['linkage' => 'Y']);

		$this->_log(20, 'auth_request', 'google');
		$this->_log(12, 'login', 'google', 'success');
		$this->_log(1, 'register', 'google', 'success');
		$this->_log(1, 'recheck', 'google', 'cancel', 'access_denied');
		$this->_log(2, 'login', 'google', 'error', 'token_error');
		// One Tap은 인증 요청 없이 기록된다
		$this->_log(30, 'login', 'google', 'success', null, 60, 'procSocialloginGoogleOneTap');
		$this->_log(10, 'auth_request', 'naver', null, null, 86400 * 2);
		$this->_log(6, 'login', 'naver', 'success', null, 86400 * 2);
		$this->_log(4, 'login', 'naver', 'error', 'invalid_state', 86400 * 2);
		$this->_log(3, 'login', 'oidc_removed', 'error', '<b>x</b>', 86400 * 20);
		// 인증 결과가 아닌 기록
		$this->_log(5, 'sns_clear', 'google', 'success', null, 60, 'procSocialloginSnsClear');
		$this->_log(1, 'delete_member', null, 'success', null, 60, 'delete_member');
		$this->_log(9, 'login', 'google', 'error', 'too_old', 86400 * 31);

		foreach ([
			// 연결, 신규, 요청, 성공, 취소, 오류, 성공률, 이탈 건수, 이탈률
			'24h' => [4, 1, 20, 43, 1, 2, 93.5, 4, 20.0],
			'7d' => [4, 2, 30, 49, 1, 6, 87.5, 4, 13.3],
			'30d' => [4, 2, 30, 49, 1, 9, 83.1, 1, 3.3],
		] as $period => $expected)
		{
			$html = $this->_dashboard(['period' => $period]);
			$summary = \Context::get('summary');
			$this->same($expected, [$summary->total_members, $summary->new_members, $summary->auth_requests, $summary->success_count, $summary->cancel_count, $summary->error_count, $summary->success_rate, $summary->drop_count, $summary->drop_rate], $period);
			$this->ok(preg_match('!period=' . $period . '"[^>]*aria-current="true"!', $html) === 1, "{$period}: 선택한 기간");
			$this->ok(str_contains($html, 'name="period" value="' . $period . '"'), "{$period}: 새로고침해도 기간을 유지한다");
		}

		// 30일: 삭제한 서비스도 표시하고, 외부 값을 이스케이프한다
		$removed = $summary->services['oidc_removed'];
		$this->same([false, 3, 'danger', '', true], [$removed->is_registered, $removed->error, $removed->status, $removed->test_url, $removed->log_url !== '']);
		$this->ok(str_contains($html, '&lt;b&gt;x&lt;/b&gt;') && !str_contains($html, '<b>x</b>'), '오류 코드를 이스케이프한다');
		$this->ok(str_contains($html, '삭제한 서비스'), '삭제한 서비스 표시');

		foreach (['7D', '', '1d', "7d' OR 1=1", ['30d']] as $value)
		{
			$this->_dashboard(['period' => $value]);
			$this->same('7d', \Context::get('summary')->period, json_encode($value));
		}
		$summary = \Context::get('summary');
		$google = $summary->services['google'];
		$this->same([43, 1, 2, 46, 'normal'], [$google->success, $google->cancel, $google->error, $google->total, $google->status], '오류가 적으면 경고하지 않는다');
		$naver = $summary->services['naver'];
		$this->same([60.0, 0.0, 40.0, 'danger'], [$naver->ok_pct, $naver->cancel_pct, $naver->error_pct, $naver->status]);
		$this->same('idle', $summary->services['kakao']->status);
		$this->same(false, isset($summary->services['oidc_removed']), '기간 안에 기록이 없는 삭제한 서비스는 제외한다');

		$this->same([['naver', 'error', 'invalid_state', 4], ['google', 'error', 'token_error', 2], ['google', 'cancel', 'access_denied', 1]], array_map(fn($item) => [$item->service, $item->result, $item->error_code, $item->count], $summary->top_errors));
		$this->same([['google', 3, 75.0], ['naver', 1, 25.0]], array_map(fn($item) => [$item->service, $item->member_count, $item->share], $summary->members));
		$this->same([3, 75.0, 1, 25.0], [$summary->signup_count, $summary->signup_rate, $summary->linked_count, $summary->linked_rate], 'SNS로 가입한 계정과 가입 후 연결한 계정');

		$html = $this->_dashboard();
		$this->ok(preg_match('!href="([^"]*search_service=naver[^"]*search_result=error[^"]*)"!', $html, $matches) === 1, '오류 코드에서 인증 기록으로 이동');
		parse_str(parse_url(html_entity_decode($matches[1] ?? ''), PHP_URL_QUERY), $query);
		$this->_call('dispSocialloginAdminLogRecord', $query);
		$this->same(4, \Context::get('total_count'), '연결한 화면에 같은 기록이 표시된다');
	}

	/** 기록이 없는 구간도 0으로 채우고, 사이트의 기본 시간대로 구간을 나눈다. */
	public function testDashboardTimeline(): void
	{
		// 한국은 15일, 뉴욕은 14일
		Clock::$now = strtotime('2026-01-15T12:34:56+09:00');
		$timezone = config('locale.default_timezone');
		try
		{
			// 내부 시간대와 같은 시간대, 날짜가 달라지는 시간대
			foreach (['Asia/Seoul', 'America/New_York'] as $name)
			{
				\Rhymix\Framework\Config::set('locale.default_timezone', $name);
				DB::getInstance()->query('DELETE FROM sociallogin_logs');
				$now = (new \DateTimeImmutable('@' . Clock::$now))->setTimezone(new \DateTimeZone($name));
				$hour = $now->setTime((int)$now->format('G'), 0);
				$day = $now->setTime(0, 0);
				$log = fn(int $count, \DateTimeImmutable $time, string $result, string $category = 'login') => $this->_log($count, $category, 'google', $result, null, Clock::$now - $time->getTimestamp());
				$log(3, $hour, 'success');
				$log(1, $hour, 'error', 'recheck');
				$log(2, $hour->modify('-23 hours'), 'cancel', 'register');
				$log(4, $day->modify('-6 days'), 'success');
				$log(5, $day->modify('-6 days')->modify('-1 second'), 'success');
				$log(6, $day->modify('-29 days'), 'error');
				$log(7, $day->modify('-29 days')->modify('-1 second'), 'error');
				// 인증 결과가 아닌 기록
				$log(8, $hour, 'success', 'sns_clear');
				$this->_log(8, 'auth_request', 'google');

				foreach (['24h' => [24, 'hour', 6, 8], '7d' => [7, 'day', 10, 7], '30d' => [30, 'day', 21, 6]] as $period => [$count, $unit, $total, $labels])
				{
					Dashboard::clearCache();
					$html = $this->_dashboard(['period' => $period]);
					$timeline = \Context::get('summary')->timeline;
					$label = "{$name}, {$period}";
					$this->same([$count, $total, $labels, $count * 10], [count($timeline->bars), $timeline->total, count(array_filter(array_column($timeline->bars, 'is_labeled'))), $timeline->width], $label);
					$expected = [];
					for ($i = $count - 1; $i >= 0; $i--)
					{
						$expected[] = $unit === 'hour' ? $hour->modify("-{$i} hours")->format('G시') : $day->modify("-{$i} days")->format('m/d');
					}
					$this->same($expected, array_column($timeline->bars, 'label'), "{$label}: 오래된 순서");

					$first = $timeline->bars[0];
					$this->same(['24h' => [0, 2, 0], '7d' => [4, 0, 0], '30d' => [0, 0, 6]][$period], [$first->success, $first->cancel, $first->error], "{$label}: 첫 구간");
					if ($unit === 'hour')
					{
						$last = $timeline->bars[23];
						$this->same([3, 0, 1, 4], [$last->success, $last->cancel, $last->error, $timeline->max], $label);
						$this->same([['success', 25.0, 75.0], ['error', 0.0, 25.0]], array_map(fn($item) => [$item->result, $item->y, $item->height], $last->segments), "{$label}: 쌓은 막대");
						$this->ok(str_contains($html, '<title>' . $hour->format('Y-m-d G시') . "\n성공 3 · 취소 0 · 오류 1</title>"), "{$label}: 툴팁");
					}
					$this->same($count, substr_count($html, 'class="is-area"'), "{$label}: 구간마다 막대 하나");
				}
			}
		}
		finally
		{
			\Rhymix\Framework\Config::set('locale.default_timezone', $timezone);
		}

		// 세로축은 가장 큰 값보다 작지 않은 짝수로 올림한다
		foreach ([1 => 2, 9 => 10, 10 => 20, 41 => 60, 100 => 200] as $count => $max)
		{
			DB::getInstance()->query('DELETE FROM sociallogin_logs');
			Dashboard::clearCache();
			$this->_log($count, 'login', 'google', 'success', null, 0);
			$this->_dashboard();
			$this->same($max, \Context::get('summary')->timeline->max, "{$count}건");
		}
	}

	/** 지표, 서비스별 결과, 오류 순위, 차트는 같은 시각부터 집계하므로 합계가 항상 같다. */
	public function testDashboardWindow(): void
	{
		Clock::$now = strtotime('2026-01-15T12:34:56+09:00');
		$timezone = config('locale.default_timezone');
		try
		{
			// 내부 시간대와의 차이가 0분, 30분, 45분 단위인 시간대
			foreach (['Asia/Seoul', 'America/New_York', 'Asia/Kolkata', 'Asia/Kathmandu'] as $name)
			{
				\Rhymix\Framework\Config::set('locale.default_timezone', $name);
				$now = (new \DateTimeImmutable('@' . Clock::$now))->setTimezone(new \DateTimeZone($name));
				foreach (['24h' => $now->setTime((int)$now->format('G'), 0)->modify('-23 hours'), '7d' => $now->setTime(0, 0)->modify('-6 days'), '30d' => $now->setTime(0, 0)->modify('-29 days')] as $period => $start)
				{
					DB::getInstance()->query('DELETE FROM sociallogin_logs');
					$age = fn(int $seconds) => Clock::$now - $start->getTimestamp() - $seconds;
					$this->_log(1, 'login', 'google', 'success', null, $age(0));
					$this->_log(2, 'login', 'google', 'error', 'inside', $age(0));
					$this->_log(3, 'register', 'naver', 'cancel', 'inside', $age(899));
					$this->_log(4, 'recheck', 'naver', 'success', null, $age(3599));
					$this->_log(5, 'login', 'google', 'success', null, 0);
					$this->_log(6, 'auth_request', 'google', null, null, $age(0));
					// 첫 구간보다 앞선 기록
					$this->_log(7, 'login', 'google', 'error', 'outside', $age(-1));
					$this->_log(8, 'login', 'google', 'success', null, $age(-1800));
					$this->_log(9, 'auth_request', 'google', null, null, $age(-1));

					Dashboard::clearCache();
					$html = $this->_dashboard(['period' => $period]);
					$summary = \Context::get('summary');
					$label = "{$name}, {$period}";
					$this->same([10, 3, 2, 15, 6], [$summary->success_count, $summary->cancel_count, $summary->error_count, $summary->completed_count, $summary->auth_requests], $label);
					$this->same([10, 3, 2], array_map(fn($result) => array_sum(array_column($summary->timeline->bars, $result)), ['success', 'cancel', 'error']), "{$label}: 차트");
					$this->same([5, 3, 2], [$summary->timeline->bars[0]->success, $summary->timeline->bars[0]->cancel, $summary->timeline->bars[0]->error], "{$label}: 첫 구간");
					$this->same(15, array_sum(array_column($summary->services, 'total')), "{$label}: 서비스");
					$this->same([3, 2], array_column($summary->top_errors, 'count'), "{$label}: 오류 순위");

					// 집계 시각도 같은 시간대로 표시한다
					$this->same($now->format('Y-m-d H:i'), $summary->generated_at, "{$label}: 집계 시각");
					$this->ok(str_contains($html, "<p>{$summary->generated_at} 기준"), "{$label}: 집계 시각 표시");
				}
			}
		}
		finally
		{
			\Rhymix\Framework\Config::set('locale.default_timezone', $timezone);
		}
	}

	/** 기록이 많은 날의 오류 1건도 보이고, 막대는 차트의 높이를 넘지 않는다. */
	public function testDashboardMinimumBar(): void
	{
		$render = \Closure::bind(fn(array $counts) => Dashboard::_getTimelineChart('7d', [['hour' => null, 'date' => '2026-01-01', 'success' => $counts[0], 'cancel' => $counts[1], 'error' => $counts[2]]])->bars[0]->segments, null, Dashboard::class);
		foreach ([
			[[0, 0, 0], []],
			[[100000, 0, 1], [['success', 50.0, 50.0], ['error', 48.5, 1.5]]],
			[[199998, 1, 1], [['success', 3.0, 97.0], ['cancel', 1.5, 1.5], ['error', 0.0, 1.5]]],
			[[1, 0, 199999], [['success', 98.5, 1.5], ['error', 0.0, 98.5]]],
			[[1, 1, 2], [['success', 75.0, 25.0], ['cancel', 50.0, 25.0], ['error', 0.0, 50.0]]],
		] as [$counts, $expected])
		{
			$this->same($expected, array_map(fn($item) => [$item->result, $item->y, $item->height], $render($counts)), json_encode($counts));
		}
	}

	public function testDashboardTopErrorsLimit(): void
	{
		foreach (range(1, 7) as $i)
		{
			$this->_log($i, 'login', 'google', $i % 2 ? 'error' : 'cancel', "code_{$i}");
		}
		$this->_log(9, 'login', 'google', 'error');
		$this->_dashboard();
		$this->same(['code_7', 'code_6', 'code_5', 'code_4', 'code_3'], array_column(\Context::get('summary')->top_errors, 'error_code'), '오류 코드가 없는 기록은 제외하고 5개만 표시한다');
	}

	public function testDashboardErrorRateThreshold(): void
	{
		Fixture::config(['sns_services' => ['google']]);
		foreach ([[0, 2, 'normal'], [28, 3, 'normal'], [27, 3, 'warning'], [8, 3, 'warning'], [7, 3, 'danger']] as [$success, $error, $expected])
		{
			DB::getInstance()->query('DELETE FROM sociallogin_logs');
			Dashboard::clearCache();
			$this->_log($success, 'login', 'google', 'success');
			$this->_log($error, 'login', 'google', 'error', 'token_error');
			$html = $this->_dashboard();
			$this->same($expected, \Context::get('summary')->services['google']->status, "성공 {$success}, 오류 {$error}");
			$this->same($expected !== 'normal', preg_match('!sla-dash-warnings.*Google 서비스의 오류율이.*?dispSocialloginAdminServiceTest!s', $html) === 1, "성공 {$success}, 오류 {$error}: 경고와 테스트 링크");
		}
	}

	public function testDashboardChecks(): void
	{
		$queue = config('queue.enabled');
		try
		{
			\Rhymix\Framework\Config::set('queue.enabled', true);
			Fixture::config(['sns_login' => 'Y', 'delete_auto_log_record' => 30, 'use_google_one_tap' => 'Y', 'sns_services' => ['google']]);
			$html = $this->_dashboard();
			$this->same(['sns_login' => 'ok', 'service' => 'ok', 'retention' => 'ok', 'queue' => 'ok', 'unneeded_data' => 'ok'], $this->_checks());
			preg_match_all('!<li class="sla-dash-check">\s*<div>\s*<strong>([^<]*)</strong>!', $html, $matches);
			$this->same(['소셜 로그인 사용', '로그인 서비스', '인증 기록 보관 기간', '비동기 작업(큐)', '저장된 SNS 정보'], $matches[1]);
			$this->ok(!str_contains($html, 'sla-dash-warnings'), '문제가 없으면 경고를 표시하지 않는다');

			\Rhymix\Framework\Config::set('queue.enabled', false);
			Fixture::config(['sns_login' => 'N', 'delete_auto_log_record' => 31, 'use_google_one_tap' => 'Y', 'sns_services' => ['naver'], 'naver_client_secret' => '']);
			Fixture::link(Fixture::member(), 'google', 'g-1', true, ['email' => 'old@test.invalid']);
			$html = $this->_dashboard();
			$expected = ['sns_login' => 'danger', 'service' => 'danger', 'retention' => 'warning', 'queue' => 'warning', 'unneeded_data' => 'warning'];
			$this->same($expected, $this->_checks());
			$this->same(['service', 'sns_login', 'retention', 'queue', 'unneeded_data', 'one_tap'], array_column(\Context::get('warnings'), 'name'));
			$this->ok(str_contains($html, '확인이 필요한 항목 6개'), '경고 요약');

			// 서비스 문제가 여러 개여도 점검 목록에는 한 줄로 표시하고, 경고에는 모두 표시한다
			$this->_log(5, 'login', 'google', 'error', 'token_error');
			Dashboard::clearCache();
			$this->_dashboard();
			$this->same([5, $expected], [count(\Context::get('checks')), $this->_checks()]);
			$this->same(7, count(\Context::get('warnings')));

			// 자동삭제를 사용하지 않으면 큐는 필요하지 않다
			Fixture::config(['delete_auto_log_record' => 0]);
			$this->_dashboard();
			$this->same(['warning', 'neutral'], [$this->_checks()['retention'], $this->_checks()['queue']]);

			// 전용 안내가 있는 항목
			\Rhymix\Framework\Storage::write(self::APPLE_DIR . 'dashboard.p8', Idp::privateKey('rsa-1'));
			Fixture::config(['apple_file_path' => self::APPLE_DIR . 'dashboard.p8']);
			Fixture::legacyLogTable();
			$html = $this->_dashboard();
			$this->ok(str_contains($html, 'id="apple_file_check"'), '키 파일의 노출 여부를 브라우저에서 확인한다');
			$this->ok(str_contains($html, 'procSocialloginAdminDropLegacyLogTable'), '예전 테이블의 안내를 표시한다');
			$this->same(5, count(\Context::get('checks')));
		}
		finally
		{
			\Rhymix\Framework\Config::set('queue.enabled', $queue);
		}
	}

	public function testDashboardRetentionNotice(): void
	{
		foreach ([['7d', 0, 0], ['7d', 7, 0], ['7d', 6, 6], ['24h', 1, 0], ['30d', 7, 7], ['30d', 30, 0]] as [$period, $days, $expected])
		{
			Fixture::config(['delete_auto_log_record' => $days]);
			$html = $this->_dashboard(['period' => $period]);
			$this->same([$expected, $expected > 0], [\Context::get('summary')->limited_days, str_contains($html, "최근 {$days}일만 보관")], "{$period}, {$days}일 보관");
		}
	}

	public function testDashboardBeforeUpdate(): void
	{
		Fixture::link(Fixture::member(), 'google', 'g-1');
		DB::getInstance()->dropTable('sociallogin_logs');
		try
		{
			$this->_dashboard();
			$summary = \Context::get('summary');
			$this->same([1, 0, 0, null, []], [$summary->total_members, $summary->auth_requests, $summary->completed_count, $summary->success_rate, $summary->timeline->bars]);
		}
		finally
		{
			\Rhymix\Modules\Sociallogin\Install::getInstance()->moduleUpdate();
		}
		$this->_log(1, 'login', 'google', 'success');
		$this->_dashboard();
		$this->same(1, \Context::get('summary')->success_count, '업데이트하면 바로 집계한다');
	}

	/** 이전 버전에서 저장한 캐시처럼 항목이 없거나 형식이 다른 값은 사용하지 않고 다시 집계한다. */
	public function testDashboardStaleCache(): void
	{
		$this->_log(2, 'login', 'google', 'success');
		$this->_dashboard();
		// 캐시를 사용하지 않는 사이트의 CLI에서도 한 요청 안에서는 값이 유지된다
		$key = 'sociallogin:dashboard:v1:7d';
		$valid = \Rhymix\Framework\Cache::get($key);
		$this->same(true, is_object($valid));

		$get = function($value) use ($key) {
			\Rhymix\Framework\Cache::set($key, $value, 300);
			return Dashboard::getSummary('7d', []);
		};
		$marked = clone $valid;
		$marked->success_count = 777;
		$this->same(777, $get($marked)->success_count, '형식이 같은 값은 그대로 사용한다');
		foreach (array_keys(get_object_vars($valid)) as $name)
		{
			$stale = clone $marked;
			unset($stale->$name);
			$summary = $get($stale);
			$this->same([2, 7, 2], [$summary->success_count, count($summary->timeline->bars), $summary->timeline->total], "{$name}: 항목이 없는 값");
			$stale->$name = null;
			$this->same(2, $get($stale)->success_count, "{$name}: 형식이 다른 값");
		}
		foreach ([new \stdClass, [], 'text', false] as $value)
		{
			$this->same(2, $get($value)->success_count, json_encode($value));
		}

		// 안쪽 구조가 다른 값
		$member = ['service' => 'google', 'member_count' => 1, 'signup_count' => 1];
		$error = ['service' => null, 'result' => 'error', 'error_code' => 'e', 'count' => 1];
		foreach ([
			['members', [$member], true],
			['members', [(object)['service' => 'google']], false],
			['members', [(object)$member], false],
			['members', [$member, ['service' => 'google']], false],
			['members', [['member_count' => '1'] + $member], false],
			['members', [['service' => null] + $member], false],
			['services', ['google' => ['success' => 1, 'cancel' => 0, 'error' => 0]], true],
			['services', ['google' => (object)['success' => 1]], false],
			['services', ['google' => ['success' => 1]], false],
			['timeline', [1], false],
			['timeline', [null], false],
			['timeline', [['hour' => null, 'date' => '2026-01-01', 'success' => 1, 'cancel' => 0]], false],
			['top_errors', [$error], true],
			['top_errors', ['text'], false],
			['top_errors', [['error_code' => null] + $error], false],
		] as [$name, $value, $is_valid])
		{
			$stale = clone $marked;
			$stale->$name = $value;
			$this->same($is_valid ? 777 : 2, $get($stale)->success_count, $name . ': ' . json_encode($value));
		}

		// 이전 키에 남은 값은 사용하지 않는다
		\Rhymix\Framework\Cache::set('sociallogin:dashboard:7d', $marked, 300);
		Dashboard::clearCache();
		$this->same(2, Dashboard::getSummary('7d', [])->success_count);
	}

	/** 캐시를 사용하는 사이트에서는 5분 동안 유지하고, 관리자가 데이터나 설정을 바꾸면 바로 다시 집계한다. */
	public function testDashboardCache(): void
	{
		$is_cached = \Rhymix\Framework\Cache::getDriverName() !== 'dummy';
		$count = function(string $period = '7d') {
			$this->_dashboard(['period' => $period]);
			return \Context::get('summary')->success_count;
		};
		$expected = 0;
		$add = function() use (&$expected) {
			$this->_log(1, 'login', 'google', 'success');
			$expected++;
		};
		$this->same([0, 0, 0], [$count('24h'), $count('7d'), $count('30d')]);
		$add();
		$this->same(array_fill(0, 3, $is_cached ? 0 : 1), [$count('24h'), $count('7d'), $count('30d')], $is_cached ? '캐시를 사용한다' : '캐시가 꺼져 있으면 매번 집계한다');
		foreach (['24h' => '24h', '30d' => '30d', 'x' => '7d', 'https://evil.test' => '7d', '' => '7d'] as $period => $redirect)
		{
			$response = $this->_call('procSocialloginAdminRefreshDashboard', ['period' => $period]);
			$this->ok(str_ends_with($response->getRedirectUrl(), 'act=dispSocialloginAdminDashboard&period=' . $redirect), $response->getRedirectUrl());
		}
		$this->same([1, 1, 1], [$count('24h'), $count('7d'), $count('30d')], '모든 기간을 다시 집계한다');

		$log_srl = Fixture::rows('SELECT log_srl FROM sociallogin_logs')[0]->log_srl;
		foreach ([
			'procSocialloginAdminSetting' => ['sns_login' => 'Y'],
			'procSocialloginAdminSaveServiceUsage' => ['listed_services' => ['google'], 'services' => ['google' => 'Y']],
			'procSocialloginAdminToggleService' => ['service' => 'google', 'enabled' => 'N'],
			'procSocialloginAdminDeleteService' => ['service' => 'google'],
			'procSocialloginAdminDeleteUnneededData' => ['confirm_delete' => 'Y'],
			'procSocialloginAdminDropLegacyLogTable' => [],
			'procSocialloginAdminDeleteLogRecord' => ['log_srl' => $log_srl],
		] as $act => $vars)
		{
			if ($act === 'procSocialloginAdminDropLegacyLogTable')
			{
				Fixture::legacyLogTable();
			}
			$count();
			$add();
			$this->_call($act, $vars);
			$expected -= $act === 'procSocialloginAdminDeleteLogRecord' ? 1 : 0;
			$this->same($expected, $count(), "{$act}: 다시 집계한다");
		}
	}
}
