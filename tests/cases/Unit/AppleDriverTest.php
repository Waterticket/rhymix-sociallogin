<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Unit;

use Rhymix\Framework\Cache;
use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\Idp;
use Rhymix\Modules\Sociallogin\Tests\Lib\MockHttp;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * Apple 드라이버. ID 토큰의 서명은 실제 라이브러리로 검증한다.
 */
class AppleDriverTest extends TestCase
{
	protected const TOKEN_URL = 'https://appleid.apple.com/auth/token';
	protected const REVOKE_URL = 'https://appleid.apple.com/auth/revoke';

	protected string $_key_file = '';

	public function setUp(): void
	{
		parent::setUp();
		$this->_key_file = tempnam(sys_get_temp_dir(), 'sl');
		file_put_contents($this->_key_file, Idp::privateKey('apple-team', 'EC'));
		Fixture::config(['apple_client_id' => Idp::CLIENT_ID, 'apple_team_id' => 'TEAM', 'apple_file_key' => 'KEYID', 'apple_file_path' => $this->_key_file]);
		MockHttp::on('GET', 'https://appleid.apple.com/auth/keys', ['keys' => [Idp::jwk('rsa-1')]]);
		Fixture::startAuth('apple');
	}

	public function tearDown(): void
	{
		if (is_file($this->_key_file))
		{
			unlink($this->_key_file);
		}
		parent::tearDown();
	}

	/** Apple이 보낸 결과를 보관한 뒤 처리한다. */
	protected function _authenticate(array $claims = [], array $response = [], string $key = 'key-1')
	{
		MockHttp::on('POST', self::TOKEN_URL, ['access_token' => 'apple-access', 'refresh_token' => 'apple-refresh', 'id_token' => Idp::sign(Idp::claims($claims + ['iss' => 'https://appleid.apple.com', 'sub' => 'apple-1']))]);
		Cache::set('sociallogin:apple_response:key-1', $response + ['code' => 'code-1', 'state' => 'state-1', 'user' => ''], 300, true);
		Fixture::newRequest(['response_key' => $key]);
		Base::getDriver('apple')->getProvider()->setHttpClient(MockHttp::client());
		return Base::getDriver('apple')->authenticate();
	}

	public function testLogin(): void
	{
		$output = $this->_authenticate(['email' => 'a@test.invalid', 'email_verified' => 'true'], ['user' => json_encode(['name' => ['firstName' => '길동', 'lastName' => '홍'], 'email' => 'fake@test.invalid'])]);
		$this->ok($output->toBool(), '인증 성공');
		$this->ok(Base::getDriver('apple')->getSNSUserInfo()->toBool(), '프로필 성공');
		$profile = Base::getDriverAuthData('apple')->profile;
		$this->same(['apple-1', '홍길동', 'a@test.invalid'], [$profile['sns_id'], $profile['user_name'], $profile['email_address']], '이메일은 서명된 값만 사용한다');
		$this->same(['access' => 'apple-access', 'refresh' => 'apple-refresh'], Base::getDriverAuthData('apple')->token);

		// 이름은 처음 한 번만 전달되므로 다시 시도할 때 세션의 이름을 사용한다
		Fixture::startAuth('apple');
		$this->_authenticate();
		Base::getDriver('apple')->getSNSUserInfo();
		$this->same('홍길동', Base::getDriverAuthData('apple')->profile['user_name']);
	}

	/** 한글 이름만 성을 앞에 붙이고, 다른 이름은 Apple이 보낸 순서를 유지한다. */
	public function testNameOrder(): void
	{
		foreach ([['길동', '홍', '홍길동'], [' 길동 ', ' 홍 ', '홍길동'], ['길동', '', '길동'], ['', '홍', '홍'], ['John', 'Smith', 'John Smith'], ['길동', 'Hong', '길동 Hong'], ['太郎', '山田', '太郎 山田'], ['', '', 'Apple User']] as [$first, $last, $expected])
		{
			$_SESSION['social_apple_name'] = [];
			Fixture::startAuth('apple');
			$this->_authenticate([], ['user' => json_encode(['name' => ['firstName' => $first, 'lastName' => $last]])]);
			Base::getDriver('apple')->getSNSUserInfo();
			$this->same($expected, Base::getDriverAuthData('apple')->profile['user_name'], "{$first}/{$last}");
		}
	}

	public function testStoredResponseIsUsedOnce(): void
	{
		$this->ok($this->_authenticate()->toBool(), '첫 번째');
		$this->rejects(fn() => Base::getDriver('apple')->authenticate(), 'msg_invalid_request', '같은 결과를 다시 사용');
		$this->rejects(fn() => $this->_authenticate([], [], 'unknown'), 'msg_invalid_request', '모르는 키');
	}

	public function testForgedResponse(): void
	{
		$this->rejects(fn() => $this->_authenticate([], ['state' => 'other']), 'msg_invalid_request', '다른 state');
		$this->rejects(fn() => $this->_authenticate([], ['code' => '']), 'msg_invalid_request', '빈 code');
		$this->same([], MockHttp::sent(self::TOKEN_URL));
		foreach (['다른 요청의 nonce' => 'x', 'nonce 없음' => null, 'nonce 배열' => ['nonce-1']] as $label => $nonce)
		{
			$this->rejects(fn() => $this->_authenticate(['nonce' => $nonce]), 'msg_invalid_request', $label);
			$this->same(null, Base::getDriverAuthData('apple'), $label);
		}
	}

	public function testForgedIdToken(): void
	{
		foreach (['다른 앱의 토큰' => ['aud' => 'other'], '다른 발급자' => ['iss' => 'https://evil.test'], '만료' => ['exp' => time() - 600], 'sub 없음' => ['sub' => '']] as $label => $claims)
		{
			$denied = false;
			try
			{
				$denied = !$this->_authenticate($claims)->toBool();
			}
			catch (\Exception $e)
			{
				$denied = true;
			}
			$this->ok($denied, "{$label}: 거부되어야 한다");
			$this->same(null, Base::getDriverAuthData('apple'), $label);
		}
	}

	public function testUnverifiedEmailIsIgnored(): void
	{
		$this->_authenticate(['email' => 'victim@test.invalid', 'email_verified' => 'false']);
		Base::getDriver('apple')->getSNSUserInfo();
		$this->ok(empty(Base::getDriverAuthData('apple')->profile['email_address']), '인증되지 않은 이메일은 사용하지 않는다');
		$this->same(false, Base::getDriver('apple')->isEmailVerified());
	}

	public function testBrokenUserField(): void
	{
		foreach (['{', '[]', '"x"', '{"name":"x"}', '{"name":{"firstName":["x"]}}'] as $user)
		{
			$_SESSION['social_apple_name'] = [];
			Fixture::startAuth('apple');
			$this->_authenticate([], ['user' => $user]);
			$this->ok(Base::getDriver('apple')->getSNSUserInfo()->toBool(), $user);
			$this->same('Apple User', Base::getDriverAuthData('apple')->profile['user_name'], $user);
		}
	}

	public function testProfileWithoutAuthentication(): void
	{
		$this->rejects(fn() => Base::getDriver('apple')->getSNSUserInfo(), 'msg_errer_api_connect');
	}

	/** 키 파일이 사라져도 탈퇴와 연결 해제는 계속되어야 한다. */
	public function testMissingKeyFile(): void
	{
		$this->same(true, Base::getDriver('apple')->isConfigured());
		unlink($this->_key_file);
		$this->same(false, Base::getDriver('apple')->isConfigured());
		$this->same('invalid', Base::getDriver('apple')->checkCredentials());
		Base::getDriver('apple')->revokeToken('token-1');
		$this->logged('Apple token revocation failed');
	}

	public function testRevokeUsesRefreshToken(): void
	{
		MockHttp::on('POST', self::REVOKE_URL, MockHttp::response(200));
		Base::getDriver('apple')->getProvider()->setHttpClient(MockHttp::client());
		Base::getDriver('apple')->revokeMemberToken((object)['access_token' => 'a', 'refresh_token' => 'r']);
		$this->same('r', MockHttp::sent(self::REVOKE_URL)[0]->body['token']);
	}

	public function testLogResult(): void
	{
		foreach ([
			['cancel', 'user_cancelled_authorize', ['code' => '', 'error' => 'user_cancelled_authorize']],
			['error', 'invalid_scope', ['code' => '', 'error' => 'invalid_scope']],
			['error', 'provider_error', ['code' => '', 'error' => '<b>x</b>']],
			['error', 'invalid_state', ['state' => 'other', 'error' => 'user_cancelled_authorize']],
			['error', 'invalid_request', ['code' => '']],
		] as [$result, $error_code, $response])
		{
			$this->failsWith($result, $error_code, fn() => $this->_authenticate([], $response), json_encode($response));
		}
		$this->rejects(fn() => $this->_authenticate([], ['code' => '', 'error' => 'user_cancelled_authorize']), 'msg_apple_access_denied');
		$this->same([], MockHttp::sent(self::TOKEN_URL));

		$this->failsWith('error', 'id_token_nonce', fn() => $this->_authenticate(['nonce' => 'x']), '다른 요청의 nonce');
		$this->failsWith('error', 'token_error', fn() => $this->_authenticate(['aud' => 'other']), '다른 앱의 토큰');
		$this->failsWith('error', 'token_error', fn() => Base::getDriver('apple')->getSNSUserInfo(), '토큰 없음');

		// 토큰 발급을 거부한 이유
		$this->_authenticate();
		MockHttp::on('POST', self::TOKEN_URL, MockHttp::response(400, ['error' => 'invalid_client']));
		Cache::set('sociallogin:apple_response:key-1', ['code' => 'c', 'state' => 'state-1', 'user' => '', 'error' => ''], 300, true);
		$this->failsWith('error', 'invalid_client', fn() => Base::getDriver('apple')->authenticate());
		$this->same('invalid_client', Base::getDriver('apple')->getLastError());
	}
}
