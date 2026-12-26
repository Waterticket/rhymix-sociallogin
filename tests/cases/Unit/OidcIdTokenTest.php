<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Unit;

use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\Idp;
use Rhymix\Modules\Sociallogin\Tests\Lib\MockHttp;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * ID 토큰 검증 (OIDC Core 3.1.3.7). 하나라도 통과하면 다른 사람으로 로그인할 수 있다.
 */
class OidcIdTokenTest extends TestCase
{
	public function setUp(): void
	{
		parent::setUp();
		Idp::mock();
	}

	protected function _verify(string $token, string $nonce = 'nonce-1', string $access_token = 'access-1'): array
	{
		return Base::getDriver('oidc')->verifyIdToken($token, $access_token, Idp::metadata(), $nonce);
	}

	/** 라이브러리가 던지는 예외도 거부로 인정하되, PHP 오류(TypeError 등)는 인정하지 않는다. */
	protected function _denied(string $token, string $label, string $code = '', string $nonce = 'nonce-1'): void
	{
		try
		{
			$this->_verify($token, $nonce);
			$this->ok(false, "{$label}: 거부되어야 한다");
		}
		catch (\Exception $e)
		{
			$this->ok($code === '' || $e->getMessage() === $code, "{$label}: {$code} — 실제: {$e->getMessage()}");
		}
	}

	public function testValidTokens(): void
	{
		$this->same('user-1', $this->_verify(Idp::sign(Idp::claims()))['sub']);
		$this->same('user-1', $this->_verify(Idp::sign(Idp::claims(), 'rsa-1', 'RSA', false))['sub'], 'kid가 없어도 키가 하나면 검증한다');
		$this->same('user-1', $this->_verify(Idp::sign(Idp::claims(['aud' => [Idp::CLIENT_ID, 'other'], 'azp' => Idp::CLIENT_ID])))['sub']);
		$this->same('user-1', $this->_verify(Idp::sign(Idp::claims(['iat' => time() + 30, 'exp' => time() - 30])))['sub'], '서버 간 시간 차이 60초까지 허용한다');

		MockHttp::on('GET', Idp::ISSUER . '/jwks', ['keys' => [Idp::jwk('ec-1', 'EC')]]);
		$this->same('user-1', $this->_verify(Idp::sign(Idp::claims(), 'ec-1', 'EC'))['sub'], 'ES256');
	}

	public function testForgedAlgorithms(): void
	{
		$this->_denied(Idp::forge(['alg' => 'none'], Idp::claims()), 'none', 'id_token_alg');
		$this->_denied(Idp::forge(['alg' => 'None', 'kid' => 'rsa-1'], Idp::claims()), 'None', 'id_token_alg');
		$public_key = openssl_pkey_get_details(openssl_pkey_get_private(Idp::privateKey('rsa-1')))['key'];
		$this->_denied(Idp::forge(['alg' => 'HS256', 'kid' => 'rsa-1'], Idp::claims(), $public_key), '공개키를 HMAC 키로 사용', 'id_token_alg');
		$this->_denied(Idp::forge(['alg' => 'HS256'], Idp::claims(), 'secret-1'), '클라이언트 시크릿으로 서명', 'id_token_alg');
		$this->_denied(Idp::forge(['alg' => ['RS256']], Idp::claims()), '배열 alg', 'id_token_alg');
	}

	public function testForgedSignature(): void
	{
		[$header, , $signature] = explode('.', Idp::sign(Idp::claims()));
		$payload = explode('.', Idp::sign(Idp::claims(['sub' => 'victim'])))[1];
		$this->_denied("{$header}.{$payload}.{$signature}", '내용만 바꾼 토큰');
		$this->_denied("{$header}.{$payload}.", '서명을 지운 토큰');

		// 공격자의 키로 서명하고 정상 키의 이름을 붙인 토큰
		$this->_denied(\Firebase\JWT\JWT::encode(Idp::claims(), Idp::privateKey('evil'), 'RS256', 'rsa-1'), '다른 키로 서명');
		$this->_denied(Idp::sign(Idp::claims(), 'evil'), '등록되지 않은 키', 'id_token_key');
		foreach (['', 'x', 'a.b', 'a.b.c', '..'] as $token)
		{
			$this->_denied($token, '형식이 깨진 토큰 ' . json_encode($token));
		}
	}

	public function testClaims(): void
	{
		foreach ([
			['iss', ['iss' => 'https://evil.test'], 'id_token_iss'],
			['iss 없음', ['iss' => null], 'id_token_iss'],
			['iss 끝의 슬래시', ['iss' => Idp::ISSUER . '/'], 'id_token_iss'],
			['다른 앱의 토큰', ['aud' => 'other'], 'id_token_aud'],
			['aud 없음', ['aud' => null], 'id_token_aud'],
			['aud가 여럿인데 azp 없음', ['aud' => [Idp::CLIENT_ID, 'other']], 'id_token_aud'],
			['azp가 다른 앱', ['azp' => 'other'], 'id_token_aud'],
			['만료', ['exp' => time() - 120], ''],
			['exp 없음', ['exp' => null], 'id_token_exp'],
			['iat 없음', ['iat' => null], 'id_token_exp'],
			['미래에 발급', ['iat' => time() + 600], ''],
			['nbf와 함께 미래에 발급', ['iat' => time() + 600, 'nbf' => time()], 'id_token_exp'],
			['다른 요청의 nonce', ['nonce' => 'other'], 'id_token_nonce'],
			['nonce 없음', ['nonce' => null], 'id_token_nonce'],
			['nonce 배열', ['nonce' => ['nonce-1']], 'id_token_nonce'],
			['sub 없음', ['sub' => null], 'id_token_sub'],
			['빈 sub', ['sub' => ' '], 'id_token_sub'],
			['숫자 sub', ['sub' => 1], 'id_token_sub'],
			['DB보다 긴 sub', ['sub' => str_repeat('a', 256)], 'id_token_sub'],
			['다른 토큰의 at_hash', ['at_hash' => 'AAAAAAAAAAAAAAAAAAAAAA'], 'id_token_at_hash'],
		] as [$label, $claims, $code])
		{
			$this->_denied(Idp::sign(Idp::claims($claims)), $label, $code);
		}
		$this->_denied(Idp::sign(Idp::claims(['nonce' => ''])), '세션에 nonce가 없음', 'id_token_nonce', '');
	}

	public function testAccessTokenHash(): void
	{
		$hash = rtrim(strtr(base64_encode(substr(hash('sha256', 'access-1', true), 0, 16)), '+/', '-_'), '=');
		$this->same($hash, $this->_verify(Idp::sign(Idp::claims(['at_hash' => $hash])))['at_hash']);
	}

	public function testKeyRotation(): void
	{
		MockHttp::on('GET', Idp::ISSUER . '/jwks', ['keys' => [Idp::jwk('rsa-1')]], ['keys' => [Idp::jwk('rsa-2')]]);
		$this->_verify(Idp::sign(Idp::claims()));
		$this->same('user-1', $this->_verify(Idp::sign(Idp::claims(), 'rsa-2'))['sub'], '키가 교체되면 새로 받아 검증한다');
		$this->same(2, count(MockHttp::$requests));
		$this->_denied(Idp::sign(Idp::claims()), '폐기된 키로 서명', 'id_token_key');
	}

	public function testUnusableKeys(): void
	{
		$key = Idp::jwk('rsa-1');
		foreach (['암호화용 키' => [['use' => 'enc'] + $key], '알고리즘이 다른 키' => [['alg' => 'RS512'] + $key], '키 종류가 다름' => [['kty' => 'EC'] + $key],
			'같은 kid가 둘' => [$key, ['kid' => 'rsa-1'] + Idp::jwk('evil')], '키가 아닌 값' => ['x', 1, null]] as $label => $keys)
		{
			\Rhymix\Framework\Cache::clearAll();
			MockHttp::on('GET', Idp::ISSUER . '/jwks', ['keys' => $keys]);
			$this->_denied(Idp::sign(Idp::claims()), $label, 'id_token_key');
		}
	}

	/** 라이브러리의 전역 설정을 바꾼 채로 두면 Apple 로그인 등 다른 검증에 영향을 준다. */
	public function testLeewayIsRestored(): void
	{
		$before = \Firebase\JWT\JWT::$leeway;
		$this->_verify(Idp::sign(Idp::claims()));
		$this->_denied(Idp::sign(Idp::claims(['exp' => time() - 120])), '만료');
		$this->same($before, \Firebase\JWT\JWT::$leeway);
	}
}
