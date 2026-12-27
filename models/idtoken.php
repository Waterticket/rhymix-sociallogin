<?php

namespace Rhymix\Modules\Sociallogin\Models;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Rhymix\Framework\Exception;

/**
 * ID 토큰 검증 (OpenID Connect, Google One Tap)
 */
class IdToken
{
	/**
	 * 허용하는 서명 알고리즘과 키 종류. none과 대칭키(HS*)는 허용하지 않으며, PS*는 phpseclib이 없어 지원하지 않음
	 */
	public const SIGNING_ALGORITHMS = [
		'RS256' => 'RSA',
		'RS384' => 'RSA',
		'RS512' => 'RSA',
		'ES256' => 'EC',
		'ES384' => 'EC',
		'ES256K' => 'EC',
		'EdDSA' => 'OKP',
	];

	/**
	 * 서버 간 시간 차이 허용 범위 (초)
	 */
	public const LEEWAY = 60;

	/**
	 * ID 토큰을 검증하고 클레임을 반환 (OIDC Core 3.1.3.7)
	 *
	 * 서명 라이브러리를 사용하므로 드라이버를 불러온 후 호출해야 함
	 *
	 * @param string[] $issuers 허용하는 발급자
	 * @param ?string $access_token 함께 발급된 액세스 토큰. 없으면 at_hash를 확인하지 않음
	 */
	public static function verify(string $id_token, string $client_id, array $issuers, string $jwks_uri, string $nonce, ?string $access_token = null): array
	{
		$claims = self::decode($id_token, $jwks_uri);
		$alg = JWT::jsonDecode(JWT::urlsafeB64Decode(explode('.', $id_token)[0]))->alg;

		if (!in_array($claims['iss'] ?? null, $issuers, true))
		{
			throw new Exception('id_token_iss');
		}

		$audiences = (array)($claims['aud'] ?? []);
		if (!in_array($client_id, $audiences, true) || ((count($audiences) > 1 || isset($claims['azp'])) && ($claims['azp'] ?? null) !== $client_id))
		{
			throw new Exception('id_token_aud');
		}

		// 만료 여부는 라이브러리에서 검증하지만, exp가 없거나 nbf가 있으면서 iat가 미래인 토큰은 통과시키므로 직접 확인
		if (!isset($claims['exp']) || !is_numeric($claims['iat'] ?? null) || intval($claims['iat']) > time() + self::LEEWAY)
		{
			throw new Exception('id_token_exp');
		}

		if ($nonce === '' || !is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce']))
		{
			throw new Exception('id_token_nonce');
		}

		if (!is_string($claims['sub'] ?? null) || trim($claims['sub']) === '' || strlen($claims['sub']) > 255)
		{
			throw new Exception('id_token_sub');
		}

		if ($access_token !== null && isset($claims['at_hash']))
		{
			$hash = hash('sha' . (preg_match('/256|384/', $alg, $matches) ? $matches[0] : '512'), $access_token, true);
			if (!is_string($claims['at_hash']) || !hash_equals(JWT::urlsafeB64Encode(substr($hash, 0, intdiv(strlen($hash), 2))), $claims['at_hash']))
			{
				throw new Exception('id_token_at_hash');
			}
		}

		return $claims;
	}

	/**
	 * 서명을 검증하고 클레임을 반환. 발급자와 대상은 호출한 쪽에서 확인해야 함
	 */
	public static function decode(string $token, string $jwks_uri): array
	{
		$header = JWT::jsonDecode(JWT::urlsafeB64Decode(explode('.', $token)[0]));
		$alg = $header->alg ?? null;
		if (!is_string($alg) || !isset(self::SIGNING_ALGORITHMS[$alg]))
		{
			throw new Exception('id_token_alg');
		}

		// 서명키가 교체되었을 수 있으므로 캐시된 키로 검증할 수 없으면 한 번만 새로 받아서 다시 시도
		$claims = null;
		$leeway = JWT::$leeway;
		JWT::$leeway = self::LEEWAY;
		try
		{
			foreach ([false, true] as $refresh)
			{
				$keys = array_values(array_filter(OidcProvider::getJwks($jwks_uri, $refresh), function($key) use($header, $alg) {
					return ($key['kty'] ?? null) === self::SIGNING_ALGORITHMS[$alg]
						&& ($key['use'] ?? 'sig') === 'sig'
						&& ($key['alg'] ?? $alg) === $alg
						&& (!isset($header->kid) || ($key['kid'] ?? null) === $header->kid);
				}));

				// kid가 없는 토큰은 사용할 수 있는 키가 하나뿐일 때만 검증 가능
				if (count($keys) !== 1)
				{
					continue;
				}

				try
				{
					$claims = json_decode(json_encode(JWT::decode($token, array_values(JWK::parseKeySet(['keys' => $keys], $alg))[0])), true);
					break;
				}
				catch (\Firebase\JWT\SignatureInvalidException $e)
				{
					if ($refresh)
					{
						throw $e;
					}
				}
			}
		}
		finally
		{
			JWT::$leeway = $leeway;
		}
		if (!$claims)
		{
			throw new Exception('id_token_key');
		}

		return $claims;
	}
}
