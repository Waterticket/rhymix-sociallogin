<?php

namespace Rhymix\Modules\Sociallogin\Tests\Lib;

/**
 * 테스트가 직접 띄우는 PHP 내장 웹서버와 쿠키를 유지하는 브라우저
 *
 * 코어가 응답을 보내고 exit하는 경로, 세션 쿠키, CSRF 검사처럼 CLI에서 확인할 수 없는 동작을 실제 HTTP로 확인한다.
 */
class WebServer
{
	/** @var array<int, resource> */
	protected static array $_processes = [];

	protected static int $_site_port = 0;

	/** 라이믹스와 테스트용 제공자를 실행하고 제공자의 주소를 돌려준다. */
	public static function start(string $idp_dir): string
	{
		self::$_site_port = self::_run(['-t', \RX_BASEDIR, \RX_BASEDIR . 'index.php']);
		return 'http://127.0.0.1:' . self::_run([__DIR__ . '/idp_server.php'], ['SL_IDP_DIR' => $idp_dir]);
	}

	public static function stop(): void
	{
		foreach (self::$_processes as $process)
		{
			proc_terminate($process);
			proc_close($process);
		}
		self::$_processes = [];
	}

	protected static function _run(array $arguments, array $env = []): int
	{
		$socket = stream_socket_server('tcp://127.0.0.1:0');
		$port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
		fclose($socket);

		$null = ['file', '/dev/null', 'w'];
		// 코어는 캐시를 꺼도 모듈 설정을 PHP 파일로 저장한다. opcache가 켜져 있으면 테스트가 바꾼 설정이 최대 2초 동안 반영되지 않는다.
		$process = proc_open(array_merge([PHP_BINARY, '-d', 'opcache.enable=0', '-S', '127.0.0.1:' . $port], $arguments), [['file', '/dev/null', 'r'], $null, $null], $pipes, \RX_BASEDIR, $env + getenv());
		self::$_processes[] = $process;
		for ($i = 0; $i < 100; $i++)
		{
			if ($connection = @fsockopen('127.0.0.1', $port))
			{
				fclose($connection);
				return $port;
			}
			usleep(50000);
		}
		throw new \RuntimeException('웹서버를 시작하지 못했습니다.');
	}

	/**
	 * http://localhost/ 로 보낸 요청은 테스트용 사이트로 연결한다. 이동할 주소는 location에 담고 따라가지 않는다.
	 *
	 * @param array $cookies 요청에 사용하고 응답의 쿠키로 갱신한다
	 * @return object{status: int, location: string, body: string, set_cookie: bool}
	 */
	public static function request(string $url, array &$cookies = [], array|string|null $post = null, array $headers = []): object
	{
		$response = (object)['status' => 0, 'location' => '', 'body' => '', 'set_cookie' => false];
		$curl = curl_init($url);
		curl_setopt_array($curl, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 20,
			CURLOPT_PROXY => '',
			CURLOPT_CONNECT_TO => ['localhost:80:127.0.0.1:' . self::$_site_port],
			CURLOPT_USERAGENT => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/140.0 Safari/537.36',
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_COOKIE => implode('; ', array_map(fn($name, $value) => "{$name}={$value}", array_keys($cookies), $cookies)),
			CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$cookies, $response) {
				if (preg_match('/^Location:\s*(.+)$/i', trim($header), $matches))
				{
					$response->location = $matches[1];
				}
				if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $header, $matches))
				{
					$response->set_cookie = true;
					$cookies[$matches[1]] = $matches[2];
				}
				return strlen($header);
			},
		]);
		if ($post !== null)
		{
			curl_setopt($curl, CURLOPT_POSTFIELDS, is_array($post) ? http_build_query($post) : $post);
		}
		$response->body = strval(curl_exec($curl));
		// 코어는 응답을 버퍼에 담은 뒤 이동할 때 302 대신 meta refresh를 사용한다
		if (preg_match('/<meta http-equiv="refresh" content="0; url=([^"]+)"/', $response->body, $matches))
		{
			$response->location = html_entity_decode($matches[1], ENT_QUOTES);
		}
		$response->status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
		return $response;
	}
}
