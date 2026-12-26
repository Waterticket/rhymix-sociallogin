<?php

namespace Rhymix\Modules\Sociallogin\Tests\Lib;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * SNS 서버 대신 응답하는 HTTP 클라이언트
 *
 * 코어의 HTTP 클래스가 사용하는 Guzzle의 전송 단계만 바꾸므로, 요청을 만들고 리다이렉트를 따라가는 과정은 실제와 같다.
 * 등록하지 않은 주소로 보내면 외부로 나가지 않고 실패한다.
 */
class MockHttp
{
	/** @var array<int, object> 보낸 요청 */
	public static array $requests = [];

	/** @var string[] 등록하지 않은 주소로 보낸 요청 */
	public static array $unexpected = [];

	protected static array $_routes = [];

	public static function reset(): void
	{
		self::$requests = self::$unexpected = self::$_routes = [];
		(new \ReflectionProperty(\Rhymix\Framework\HTTP::class, '_client'))->setValue(null, self::client(['http_errors' => false]));
	}

	public static function client(array $options = []): \GuzzleHttp\Client
	{
		return new \GuzzleHttp\Client($options + ['handler' => \GuzzleHttp\HandlerStack::create([self::class, 'handle'])]);
	}

	/**
	 * 주소에 응답을 등록한다. 여러 개를 등록하면 차례로 사용하고 마지막 응답은 계속 사용한다.
	 *
	 * @param mixed ...$responses 배열(JSON 200), [상태, 배열 또는 문자열, 헤더]를 담은 self::response(), null(연결 실패), 콜백
	 */
	public static function on(string $method, string $url, ...$responses): void
	{
		self::$_routes["{$method} {$url}"] = $responses;
	}

	public static function response(int $status, $body = '', array $headers = []): Response
	{
		return new Response($status, $headers, is_array($body) ? json_encode($body) : $body);
	}

	public static function handle(RequestInterface $request, array $options)
	{
		$url = strval($request->getUri()->withQuery('')->withFragment(''));
		$body = [];
		parse_str(strval($request->getBody()), $body);
		$entry = (object)[
			'method' => $request->getMethod(),
			'url' => $url,
			'query' => $request->getUri()->getQuery(),
			'body' => $body,
			'authorization' => $request->getHeaderLine('Authorization'),
			'timeout' => $options['timeout'] ?? 0,
		];

		$key = $request->getMethod() . ' ' . $url;
		if (!isset(self::$_routes[$key]))
		{
			self::$unexpected[] = $key;
			return Create::rejectionFor(new \GuzzleHttp\Exception\ConnectException('등록하지 않은 요청: ' . $key, $request));
		}
		self::$requests[] = $entry;

		$response = count(self::$_routes[$key]) > 1 ? array_shift(self::$_routes[$key]) : self::$_routes[$key][0];
		if ($response instanceof \Closure)
		{
			$response = $response($entry);
		}
		if ($response === null)
		{
			return Create::rejectionFor(new \GuzzleHttp\Exception\ConnectException('Connection timed out', $request));
		}
		if (is_array($response))
		{
			$response = self::response(200, $response);
		}

		$response->getBody()->rewind();
		if (isset($options['progress']))
		{
			try
			{
				$options['progress']($response->getBody()->getSize(), $response->getBody()->getSize(), 0, 0);
			}
			catch (\Throwable $e)
			{
				return Create::rejectionFor($e);
			}
		}
		if (isset($options['sink']) && is_string($options['sink']))
		{
			file_put_contents($options['sink'], strval($response->getBody()));
		}
		return Create::promiseFor($response);
	}

	/** 특정 주소로 보낸 요청 */
	public static function sent(string $url): array
	{
		return array_values(array_filter(self::$requests, fn($request) => $request->url === $url));
	}
}
