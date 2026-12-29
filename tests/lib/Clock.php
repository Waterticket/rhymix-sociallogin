<?php

/**
 * 테스트에서 현재 시각을 고정한다.
 *
 * 모듈의 Models 네임스페이스에서 역슬래시 없이 호출한 time()만 바뀐다. DB, 캐시, 코어, 테스트용 웹서버의 시각은 그대로다.
 */
namespace Rhymix\Modules\Sociallogin\Tests\Lib
{
	class Clock
	{
		/** 고정한 시각. null이면 실제 시각을 사용한다. */
		public static ?int $now = null;

		public static function time(): int
		{
			return self::$now ?? \time();
		}
	}
}

namespace Rhymix\Modules\Sociallogin\Models
{
	function time(): int
	{
		return \Rhymix\Modules\Sociallogin\Tests\Lib\Clock::time();
	}
}
