<?php

namespace Rhymix\Modules\Sociallogin\Models;

use Rhymix\Framework\Security;

/**
 * DB에 저장하는 SNS 토큰의 암호화
 *
 * enc:{방식}:{암호화한 값} 형식으로 저장하므로, 암호화 방식을 추가하더라도 기존에 저장한 값과 구분할 수 있음
 */
class Token
{
	/**
	 * 라이믹스 기본 암호화 (Security::encrypt)
	 */
	protected const PREFIX_RHYMIX = 'enc:rhymix:';

	public static function encrypt(string $token): string
	{
		return $token === '' ? '' : self::PREFIX_RHYMIX . Security::encrypt($token);
	}

	/**
	 * 암호화하지 않고 저장했던 예전 토큰은 그대로 반환하고, 복호화할 수 없으면 빈 문자열을 반환
	 */
	public static function decrypt(string $value): string
	{
		if (!str_starts_with($value, 'enc:'))
		{
			return $value;
		}

		$token = str_starts_with($value, self::PREFIX_RHYMIX) ? Security::decrypt(substr($value, strlen(self::PREFIX_RHYMIX))) : false;
		if (!is_string($token))
		{
			trigger_error('Stored SNS token could not be decrypted', E_USER_WARNING);
			return '';
		}
		return $token;
	}
}
