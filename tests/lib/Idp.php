<?php

namespace Rhymix\Modules\Sociallogin\Tests\Lib;

use Firebase\JWT\JWT;

/**
 * 테스트용 OpenID Connect 제공자. ID 토큰에 실제로 서명하므로 서명 검증을 건너뛰지 않는다.
 */
class Idp
{
	public const ISSUER = 'https://idp.test';
	public const CLIENT_ID = 'client-1';

	/** @var array<string, array{0: string, 1: array}> kid => [개인키(PEM), 공개키(JWK)] */
	protected static array $_keys = [];

	/** 키를 만들고 공개키(JWK)를 돌려준다. 같은 kid는 다시 만들지 않는다. */
	public static function jwk(string $kid, string $type = 'RSA'): array
	{
		if (!isset(self::$_keys[$kid]))
		{
			$key = openssl_pkey_new($type === 'RSA' ? ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048] : ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
			openssl_pkey_export($key, $pem);
			$details = openssl_pkey_get_details($key);
			$jwk = $type === 'RSA'
				? ['kty' => 'RSA', 'alg' => 'RS256', 'n' => self::_encode($details['rsa']['n']), 'e' => self::_encode($details['rsa']['e'])]
				: ['kty' => 'EC', 'alg' => 'ES256', 'crv' => 'P-256', 'x' => self::_encode(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)), 'y' => self::_encode(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT))];
			self::$_keys[$kid] = [$pem, $jwk + ['kid' => $kid, 'use' => 'sig']];
		}
		return self::$_keys[$kid][1];
	}

	public static function privateKey(string $kid, string $type = 'RSA'): string
	{
		self::jwk($kid, $type);
		return self::$_keys[$kid][0];
	}

	/** 정상적인 클레임에 값을 덮어쓴다. null을 넘기면 해당 클레임을 뺀다. */
	public static function claims(array $claims = []): array
	{
		return array_filter($claims + [
			'iss' => self::ISSUER,
			'aud' => self::CLIENT_ID,
			'sub' => 'user-1',
			'nonce' => 'nonce-1',
			'iat' => time(),
			'exp' => time() + 300,
		], fn($value) => $value !== null);
	}

	public static function sign(array $claims, string $kid = 'rsa-1', string $type = 'RSA', bool $with_kid = true): string
	{
		return JWT::encode($claims, self::privateKey($kid, $type), $type === 'RSA' ? 'RS256' : 'ES256', $with_kid ? $kid : null);
	}

	/** 서명 라이브러리를 거치지 않고 임의의 헤더로 토큰을 만든다. */
	public static function forge(array $header, array $claims, string $hmac_key = ''): string
	{
		$input = self::_encode(json_encode($header)) . '.' . self::_encode(json_encode($claims));
		return $input . '.' . ($hmac_key === '' ? '' : self::_encode(hash_hmac('sha256', $input, $hmac_key, true)));
	}

	public static function metadata(string $issuer = self::ISSUER): array
	{
		return [
			'issuer' => $issuer,
			'authorization_endpoint' => $issuer . '/authorize',
			'token_endpoint' => $issuer . '/token',
			'userinfo_endpoint' => $issuer . '/userinfo',
			'jwks_uri' => $issuer . '/jwks',
			'revocation_endpoint' => $issuer . '/revoke',
		];
	}

	/** 제공자 설정의 기본값 */
	public static function provider(array $values = []): array
	{
		return $values + ['name' => '테스트 IdP', 'issuer' => self::ISSUER, 'client_id' => self::CLIENT_ID, 'client_secret' => 'raw:secret-1'];
	}

	/** 제공자의 모든 주소를 정상 응답으로 등록한다. ID 토큰의 nonce는 현재 세션의 값을 사용한다. */
	public static function mock(array $claims = [], array $userinfo = [], array $token = []): void
	{
		MockHttp::on('GET', self::ISSUER . '/.well-known/openid-configuration', self::metadata());
		MockHttp::on('GET', self::ISSUER . '/jwks', ['keys' => [self::jwk('rsa-1')]]);
		$nonce = $_SESSION['sociallogin_auth']['nonce'] ?? 'nonce-1';
		MockHttp::on('POST', self::ISSUER . '/token', $token + [
			'access_token' => 'oidc-access', 'refresh_token' => 'oidc-refresh', 'token_type' => 'Bearer',
			'id_token' => self::sign(self::claims($claims + ['nonce' => $nonce])),
		]);
		MockHttp::on('GET', self::ISSUER . '/userinfo', $userinfo + ['sub' => $claims['sub'] ?? 'user-1']);
		MockHttp::on('POST', self::ISSUER . '/revoke', MockHttp::response(200));
	}

	protected static function _encode(string $value): string
	{
		return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
	}
}
