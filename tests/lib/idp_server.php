<?php

/**
 * 테스트용 OpenID Connect 제공자 서버. WebServer가 PHP 내장 웹서버로 실행한다.
 *
 * 실제 제공자처럼 인증 코드를 한 번만 받고 redirect_uri, 클라이언트 시크릿, PKCE를 검사한다.
 */

if (PHP_SAPI !== 'cli-server' || !($dir = getenv('SL_IDP_DIR')) || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1')
{
	exit(1);
}

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$issuer = 'http://' . $_SERVER['HTTP_HOST'];
$user = json_decode(file_get_contents($dir . '/user.json'), true);

function respond(int $status, array $body): never
{
	http_response_code($status);
	header('Content-Type: application/json');
	echo json_encode($body);
	exit;
}

switch (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))
{
	case '/.well-known/openid-configuration':
		respond(200, [
			'issuer' => $issuer, 'authorization_endpoint' => $issuer . '/authorize', 'token_endpoint' => $issuer . '/token',
			'userinfo_endpoint' => $issuer . '/userinfo', 'jwks_uri' => $issuer . '/jwks', 'revocation_endpoint' => $issuer . '/revoke',
		]);

	case '/jwks':
		respond(200, ['keys' => [json_decode(file_get_contents($dir . '/jwk.json'), true)]]);

	// 사용자가 로그인과 동의를 마친 것으로 처리한다.
	case '/authorize':
		$code = bin2hex(random_bytes(16));
		file_put_contents($dir . '/code_' . $code, json_encode($_GET));
		header('Location: ' . $_GET['redirect_uri'] . (str_contains($_GET['redirect_uri'], '?') ? '&' : '?') . http_build_query(['code' => $code, 'state' => $_GET['state'], 'iss' => $issuer]), true, 302);
		exit;

	case '/token':
		$file = $dir . '/code_' . preg_replace('/[^0-9a-f]/', '', $_POST['code'] ?? '');
		if (!is_file($file))
		{
			respond(400, ['error' => 'invalid_grant']);
		}
		$request = json_decode(file_get_contents($file), true);
		unlink($file);
		$challenge = rtrim(strtr(base64_encode(hash('sha256', $_POST['code_verifier'] ?? '', true)), '+/', '-_'), '=');
		if (($_SERVER['PHP_AUTH_USER'] ?? '') !== 'client-1' || ($_SERVER['PHP_AUTH_PW'] ?? '') !== 'secret-1')
		{
			respond(401, ['error' => 'invalid_client']);
		}
		if (($request['code_challenge'] ?? '') !== $challenge || $request['redirect_uri'] !== ($_POST['redirect_uri'] ?? ''))
		{
			respond(400, ['error' => 'invalid_grant']);
		}
		respond(200, ['access_token' => 'access-1', 'token_type' => 'Bearer', 'id_token' => Firebase\JWT\JWT::encode([
			'iss' => $issuer, 'aud' => 'client-1', 'sub' => $user['sub'], 'nonce' => $request['nonce'], 'iat' => time(), 'exp' => time() + 300,
		], file_get_contents($dir . '/key.pem'), 'RS256', 'rsa-1')]);

	case '/userinfo':
		respond(($_SERVER['HTTP_AUTHORIZATION'] ?? '') === 'Bearer access-1' ? 200 : 401, $user);

	default:
		respond(404, []);
}
