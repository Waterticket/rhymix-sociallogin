<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Unit;

use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Drivers\Oidc;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\Idp;
use Rhymix\Modules\Sociallogin\Tests\Lib\MockHttp;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * OpenID Connect 로그인 과정과 프로필 처리
 */
class OidcDriverTest extends TestCase
{
	/** 인증 결과를 처리한다. */
	protected function _authenticate(array $vars = [])
	{
		Fixture::newRequest($vars + ['code' => 'code-1', 'state' => 'state-1']);
		return Base::getDriver('oidc')->authenticate();
	}

	protected function _login(array $claims = [], array $userinfo = []): array
	{
		\Rhymix\Framework\Cache::clearAll();
		Fixture::startAuth('oidc');
		Idp::mock($claims, $userinfo);
		$this->ok($this->_authenticate()->toBool(), '인증에 성공해야 한다');
		$this->ok(Base::getDriver('oidc')->getSNSUserInfo()->toBool(), '프로필 조회에 성공해야 한다');
		return Base::getDriverAuthData('oidc')->profile;
	}

	public function testAuthUrl(): void
	{
		Fixture::startAuth('oidc');
		Idp::mock();
		parse_str(parse_url(Base::getDriver('oidc')->createAuthUrl(), PHP_URL_QUERY), $query);
		$auth = $_SESSION['sociallogin_auth'];
		$this->same(['state-1', $auth['nonce'], 'openid profile email', 'S256'], [$query['state'], $query['nonce'], $query['scope'], $query['code_challenge_method']]);
		$this->ok($auth['nonce'] !== 'nonce-1' && $auth['code_verifier'] !== 'verifier-1', 'nonce와 PKCE는 매번 새로 만든다');

		Fixture::config(['store_token' => 'Y', 'oidc_providers' => ['oidc' => Idp::provider(['use_pkce' => 'N', 'scopes' => 'openid offline_access'])]]);
		parse_str(parse_url(Base::getDriver('oidc')->createAuthUrl(), PHP_URL_QUERY), $query);
		$this->same('openid offline_access', $query['scope'], '토큰을 보관할 때만 offline_access를 요청한다');
		$this->ok(!isset($query['code_challenge']) && !isset($_SESSION['sociallogin_auth']['code_verifier']), '이전 PKCE 값이 남지 않는다');
	}

	public function testForgedCallback(): void
	{
		Idp::mock();
		foreach (['다른 state' => ['state' => 'x'], 'state 배열' => ['state' => ['state-1']]] as $label => $vars)
		{
			Fixture::startAuth('oidc');
			$this->rejects(fn() => $this->_authenticate($vars), 'msg_invalid_request', $label);
		}
		Fixture::startAuth('oidc');
		unset($_SESSION['sociallogin_auth']['nonce']);
		$this->rejects(fn() => $this->_authenticate(), 'msg_invalid_request', 'nonce 없는 세션');

		Fixture::startAuth('oidc');
		$this->rejects(fn() => $this->_authenticate(['error' => 'access_denied']), 'msg_oidc_access_denied');
		$this->same(0, count(MockHttp::$requests), '토큰을 요청하지 않는다');

		$this->rejects(fn() => $this->_authenticate(['iss' => 'https://evil.test']), null, '다른 제공자의 응답');
		$this->logged('iss');
		$this->same([], MockHttp::sent(Idp::ISSUER . '/token'));

		$message = $this->rejects(fn() => $this->_authenticate(['error' => '<img src=x onerror=alert(1)>']));
		$this->ok(!str_contains($message, '<'), '제공자가 보낸 오류를 그대로 출력하지 않는다');
		$this->logged('OIDC login failed');
	}

	public function testTokenRequestAuthentication(): void
	{
		$secret = 'p@ss:word/+';
		foreach (['client_secret_basic', 'client_secret_post', 'none'] as $method)
		{
			Fixture::config(['oidc_providers' => ['oidc' => Idp::provider(['client_secret' => 'raw:' . $secret, 'token_endpoint_auth_method' => $method])]]);
			$this->_login();
			$sent = MockHttp::sent(Idp::ISSUER . '/token');
			$request = end($sent);
			$this->same([
				'client_secret_basic' => ['Basic ' . base64_encode('client-1:' . urlencode($secret)), null, null],
				'client_secret_post' => ['', 'client-1', $secret],
				'none' => ['', 'client-1', null],
			][$method], [$request->authorization, $request->body['client_id'] ?? null, $request->body['client_secret'] ?? null], $method);
			$this->same('verifier-1', $request->body['code_verifier'], $method);
		}
	}

	public function testBrokenTokenResponses(): void
	{
		foreach (['연결 실패' => null, '오류' => MockHttp::response(400, ['error' => 'invalid_grant']), 'ID 토큰 없음' => ['access_token' => 'a'], 'ID 토큰이 배열' => ['access_token' => 'a', 'id_token' => []],
			'깨진 ID 토큰' => ['access_token' => 'a', 'id_token' => 'x.y.z'], 'access 토큰이 배열' => ['access_token' => ['a'], 'id_token' => 'x'], 'Bearer가 아님' => ['access_token' => 'a', 'token_type' => 'mac', 'id_token' => 'x']] as $label => $response)
		{
			Fixture::startAuth('oidc');
			Idp::mock();
			MockHttp::on('POST', Idp::ISSUER . '/token', $response);
			$this->rejects(fn() => $this->_authenticate(), null, $label);
			$this->logged('OIDC login failed', $label);
			$this->same(null, Base::getDriverAuthData('oidc'), "{$label}: 토큰을 저장하지 않는다");
			$this->rejects(fn() => Base::getDriver('oidc')->getSNSUserInfo(), 'msg_errer_api_connect', "{$label}: 인증 없이 프로필을 조회할 수 없다");
		}
	}

	/** 이전 로그인의 ID 토큰을 다시 사용하는 공격 */
	public function testReplayedIdToken(): void
	{
		Fixture::startAuth('oidc');
		Idp::mock(['nonce' => 'old-nonce']);
		MockHttp::on('POST', Idp::ISSUER . '/token', ['access_token' => 'a', 'id_token' => Idp::sign(Idp::claims(['nonce' => 'old-nonce']))]);
		$this->rejects(fn() => $this->_authenticate());
		$this->logged('id_token_nonce');
	}

	/** UserInfo의 sub가 ID 토큰과 다르면 다른 사람의 정보이다. */
	public function testUserInfoMustBelongToSameUser(): void
	{
		foreach (['다른 사람' => ['sub' => 'other'], 'sub 없음' => ['name' => 'x'], 'sub 배열' => ['sub' => ['user-1']], '차단된 계정' => MockHttp::response(403, ['sub' => 'user-1']), '연결 실패' => null] as $label => $response)
		{
			Fixture::startAuth('oidc');
			Idp::mock();
			MockHttp::on('GET', Idp::ISSUER . '/userinfo', $response);
			$this->_authenticate();
			$this->rejects(fn() => Base::getDriver('oidc')->getSNSUserInfo(), null, $label);
			$this->logged('userinfo', $label);
			$this->ok(empty(Base::getDriverAuthData('oidc')->profile), "{$label}: 프로필을 저장하지 않는다");
		}
	}

	public function testEmailVerificationComesFromSameSource(): void
	{
		$this->same(['a@test.invalid', true], array_values(array_intersect_key($this->_login(['email' => 'a@test.invalid', 'email_verified' => true]), ['email_address' => 1, 'email_verified' => 1])));

		$profile = $this->_login(['email' => 'a@test.invalid', 'email_verified' => true], ['email' => 'victim@test.invalid']);
		$this->same(['victim@test.invalid', false], [$profile['email_address'], $profile['email_verified']], 'UserInfo의 이메일에 ID 토큰의 인증 여부를 붙이지 않는다');
		$profile = $this->_login(['email' => 'victim@test.invalid'], ['email_verified' => true]);
		$this->same(['victim@test.invalid', false], [$profile['email_address'], $profile['email_verified']], 'ID 토큰의 이메일에 UserInfo의 인증 여부를 붙이지 않는다');

		foreach (['주소가 아님', 'a@b@c', str_repeat('a', 250) . '@test.invalid', ['a@test.invalid']] as $email)
		{
			$profile = $this->_login(['email' => $email, 'email_verified' => true]);
			$this->same(['', false], [$profile['email_address'], $profile['email_verified']], json_encode($email));
		}

		Fixture::config(['oidc_providers' => ['oidc' => Idp::provider(['require_verified_email' => 'Y'])]]);
		$this->same('', $this->_login(['email' => 'a@test.invalid'])['email_address'], '인증된 이메일만 사용하는 설정');
	}

	public function testProfileValuesAreSanitized(): void
	{
		$profile = $this->_login(['name' => " 홍\u{202E}길\0동 ", 'website' => 'javascript:alert(1)', 'profile' => 'https://a.test/' . str_repeat('a', 300), 'picture' => 'file:///etc/passwd', 'phone_number' => '010']);
		$this->same(['홍길동', '', ''], [$profile['user_name'], $profile['url'], $profile['profile_image']]);
		$this->ok(!isset($profile['etc']['phone_number']), '사용하지 않는 개인정보는 보관하지 않는다');
		$this->same('', Base::getDriver('oidc')->getProfileExtend()->homepage);

		$this->same(40, mb_strlen($this->_login(['name' => str_repeat('가', 100)])['user_name']), 'DB 컬럼 길이에 맞춘다');
		$this->same('테스트 IdP User', $this->_login(['name' => ['x'], 'nickname' => ' '])['user_name']);
	}

	public function testBirthdate(): void
	{
		foreach (['1990-01-02' => '19900102', '0000-01-02' => '', '1990' => '', '1990-02-30' => '', "1990-01-02\n" => ''] as $birthdate => $expected)
		{
			$this->_login(['birthdate' => strval($birthdate)]);
			$this->same($expected, Base::getDriver('oidc')->getProfileExtend()->birthday, json_encode($birthdate));
		}
	}

	/** 프로필 이미지는 서버가 직접 내려받으므로 내부망 주소를 거부해야 한다(SSRF). */
	public function testProfileImageFromInternalNetworkIsRejected(): void
	{
		foreach (['http://127.0.0.1/', 'http://10.0.0.1/', 'http://172.16.0.1/', 'http://192.168.0.1/', 'http://169.254.169.254/latest/meta-data', 'http://0.0.0.0/', 'http://[::1]/', 'http://[fc00::1]/', 'http://[fe80::1]/',
			'http://[::ffff:127.0.0.1]/', 'http://[::ffff:7f00:1]/', 'http://[0:0:0:0:0:ffff:a9fe:a9fe]/', 'http://[::127.0.0.1]/', 'http://100.64.0.1/', 'http://100.127.255.255/', 'http://192.0.0.1/', 'http://198.19.0.1/',
			'http://localhost/', 'http://user:pass@8.8.8.8/', 'http://user@8.8.8.8/', 'ftp://8.8.8.8/', '//8.8.8.8/', ''] as $url)
		{
			$this->same(false, self::invoke(Oidc::class, '_isPublicUrl', $url), $url);
		}
		foreach (['https://8.8.8.8/a.png', 'https://[2001:4860:4860::8888]/a.png', 'http://100.63.255.255/', 'http://100.128.0.1/', 'http://198.20.0.1/'] as $url)
		{
			$this->same(true, self::invoke(Oidc::class, '_isPublicUrl', $url), $url);
		}
	}

	public function testRevocation(): void
	{
		Idp::mock();
		Base::getDriver('oidc')->revokeToken('');
		$this->same(0, count(MockHttp::$requests));

		Base::getDriver('oidc')->revokeMemberToken((object)['access_token' => 'a', 'refresh_token' => 'r']);
		$this->same('r', MockHttp::sent(Idp::ISSUER . '/revoke')[0]->body['token'], 'refresh 토큰을 우선 파기한다');

		Base::setDriverAuthData('oidc', 'token', ['access' => 'a', 'refresh' => 'session-refresh']);
		Base::getDriver('oidc')->revokeToken('다른 회원의 토큰');
		$this->same('다른 회원의 토큰', MockHttp::sent(Idp::ISSUER . '/revoke')[1]->body['token'], '현재 세션의 토큰을 대신 파기하지 않는다');

		MockHttp::on('POST', Idp::ISSUER . '/revoke', MockHttp::response(500));
		Base::getDriver('oidc')->revokeToken('a');
		$this->logged('revocation failed', '제공자 오류로 탈퇴가 중단되지 않고 기록만 남긴다');
	}

	public function testRefreshFailure(): void
	{
		Idp::mock();
		MockHttp::on('POST', Idp::ISSUER . '/token', MockHttp::response(400, ['error' => 'invalid_grant']));
		$this->same([], Base::getDriver('oidc')->refreshToken('r'));
		$this->logged('invalid_grant');
	}

	public function testCredentialCheck(): void
	{
		foreach ([['valid', MockHttp::response(400, ['error' => 'invalid_grant'])], ['invalid', MockHttp::response(401, ['error' => 'invalid_client'])], ['unknown', null]] as [$expected, $response])
		{
			Idp::mock();
			MockHttp::on('POST', Idp::ISSUER . '/token', $response);
			$this->same($expected, Base::getDriver('oidc')->checkCredentials());
		}
		MockHttp::on('GET', Idp::ISSUER . '/jwks', null);
		$this->same('invalid', Base::getDriver('oidc')->checkCredentials(), '서명키를 받을 수 없으면 로그인할 수 없다');
	}

	public function testLogResult(): void
	{
		Idp::mock();
		Fixture::startAuth('oidc');
		foreach ([
			['cancel', 'access_denied', ['error' => 'access_denied']],
			['error', 'invalid_state', ['error' => 'access_denied', 'state' => 'other']],
			['error', 'login_required', ['error' => 'login_required']],
			['error', 'invalid_request', ['code' => '']],
			['error', 'invalid_issuer', ['iss' => 'https://evil.test']],
		] as [$result, $error_code, $vars])
		{
			$this->failsWith($result, $error_code, fn() => $this->_authenticate($vars), json_encode($vars));
		}
		foreach ([['token_error', null], ['invalid_grant', MockHttp::response(400, ['error' => 'invalid_grant'])], ['id_token', ['access_token' => 'a', 'id_token' => 'x.y.z']]] as [$error_code, $response])
		{
			MockHttp::on('POST', Idp::ISSUER . '/token', $response);
			$this->failsWith('error', $error_code, fn() => $this->_authenticate());
		}

		Idp::mock();
		MockHttp::on('GET', Idp::ISSUER . '/userinfo', null);
		$this->_authenticate();
		$this->failsWith('error', 'profile_error', fn() => Base::getDriver('oidc')->getSNSUserInfo());

		\Rhymix\Framework\Cache::clearAll();
		MockHttp::on('GET', Idp::ISSUER . '/.well-known/openid-configuration', null);
		$this->failsWith('error', 'msg_oidc_discovery_failed', fn() => $this->_authenticate());
		$this->logged('OIDC login failed');
	}
}
