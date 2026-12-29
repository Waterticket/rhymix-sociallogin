<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Integration;

use Rhymix\Framework\DB;
use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Models\Config;
use Rhymix\Modules\Sociallogin\Models\OidcProvider;
use Rhymix\Modules\Sociallogin\Models\Service;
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

		foreach (['dispSocialloginAdminSetting' => 'dispSocialloginAdminSetting', 'dispMemberAdminConfig' => 'dispSocialloginAdminSettingApi', 'https://evil.test' => 'dispSocialloginAdminSettingApi'] as $return_act => $expected)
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

		foreach (['dispSocialloginAdminSetting' => 'dispSocialloginAdminSetting', 'dispSocialloginAdminSettingApi' => 'dispSocialloginAdminSettingApi', 'dispMemberAdminConfig' => 'dispSocialloginAdminSettingApi', 'https://evil.test' => 'dispSocialloginAdminSettingApi'] as $return_act => $expected)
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
		foreach (['dispSocialloginAdminLogRecord' => 'dispSocialloginAdminLogRecord', 'dispSocialloginAdminServiceForm' => 'dispSocialloginAdminSetting', 'https://evil.test/' => 'dispSocialloginAdminSetting', '' => 'dispSocialloginAdminSetting'] as $return_act => $expected)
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
}
