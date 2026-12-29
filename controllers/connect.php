<?php

namespace Rhymix\Modules\Sociallogin\Controllers;

use BaseObject;
use Context;
use FileHandler;
use MemberController;
use MemberModel;
use PointController;
use Rhymix\Framework\Exceptions\DBError;
use Rhymix\Framework\Exceptions\InvalidRequest;
use Rhymix\Framework\Exception;
use Rhymix\Framework\Helpers\DBResultHelper;
use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Models\Agreement as AgreementModel;
use Rhymix\Modules\Sociallogin\Models\Config as ConfigModel;
use Rhymix\Modules\Sociallogin\Models\Service as ServiceModel;
use Rhymix\Modules\Sociallogin\Models\Token as TokenModel;
use Rhymix\Modules\Sociallogin\Models\User as UserModel;

class Connect extends Base
{
	/**
	 * SNS에서 가져오는 프로필 이미지의 최대 크기 (바이트)
	 */
	public const PROFILE_IMAGE_MAX_SIZE = 5 * 1024 * 1024;

	/**
	 * Apple 계정 변경 알림 수신. Apple 서버가 직접 호출하므로 로그인이나 CSRF 토큰 대신 서명으로 확인
	 */
	public function procSocialloginAppleNotification()
	{
		Context::setResponseMethod('JSON');

		$payload = Context::get('payload');
		if (!ServiceModel::isRegistered('apple') || !is_string($payload) || $payload === '' || strlen($payload) > 8192)
		{
			$this->_failNotification(400);
			return;
		}

		try
		{
			$event = self::getDriver('apple')->parseNotification($payload);
		}
		catch (\Throwable $e)
		{
			// Apple의 공개키를 받지 못한 것은 알림의 문제가 아니므로 구분
			$this->_failNotification($e->getMessage() === 'sociallogin.msg_oidc_jwks_failed' ? 500 : 400);
			return;
		}

		// 연결된 회원이 없거나, 연결을 해제하고 다시 연결하기 전에 발생한 이벤트는 무시
		$sns_info = UserModel::getMemberSnsById($event->sub, 'apple');
		if (!$sns_info || $event->time < ztime($sns_info->regdate))
		{
			return;
		}

		$args = new \stdClass;
		$args->member_srl = $sns_info->member_srl;
		$args->service = 'apple';
		switch ($event->type)
		{
			case 'email-disabled':
			case 'email-enabled':
				$allow_mailing = $this->_updateEmailForwarding($event, $sns_info);
				$output = new BaseObject($allow_mailing === false ? -1 : 0);
				break;

			// 연결을 삭제하면 다시 동의해도 이메일 중복으로 로그인할 수 없으므로, 무효가 된 토큰만 삭제
			case 'consent-revoked':
				$args->access_token = $args->refresh_token = '';
				$output = executeQuery('sociallogin.updateMemberSns', $args);
				break;

			case 'account-deleted':
				$output = executeQuery('sociallogin.deleteMemberSns', $args);
				break;

			default:
				return;
		}
		if (!$output->toBool())
		{
			$this->_failNotification(500);
			return;
		}

		// 로그 기록
		$info = new \stdClass;
		$info->sns = 'apple';
		$info->type = str_replace('-', '_', $event->type) . (empty($allow_mailing) ? '' : '_mailing');
		$info->member_srl = $sns_info->member_srl;
		self::logRecord('procSocialloginAppleNotification', $info);
	}

	/**
	 * 메일 전달 상태를 저장하고 회원의 메일 수신 여부에 반영
	 *
	 * email_forwarding 값은 Y(켜짐), N(꺼짐), M(꺼짐, 이 알림 때문에 메일 수신을 해제함).
	 * 회원이 사이트에서 직접 거부한 메일 수신을 다시 켜지 않도록, M인 경우에만 되돌림
	 *
	 * @return string|false|null 변경한 메일 수신 여부. 변경하지 않았으면 null, 저장하지 못했으면 false
	 */
	protected function _updateEmailForwarding(object $event, object $sns_info)
	{
		$member_info = MemberModel::getMemberInfoByMemberSrl($sns_info->member_srl);
		$was_changed = ($sns_info->email_forwarding ?? '') === 'M';
		$allow_mailing = null;
		if ($event->type === 'email-enabled')
		{
			$email_forwarding = 'Y';
			if ($was_changed && $member_info->allow_mailing !== 'Y')
			{
				$allow_mailing = 'Y';
			}
		}
		// 다른 이메일 주소를 사용하는 회원은 전달을 꺼도 메일을 받을 수 있으므로 제외
		elseif ($event->email !== '' && strcasecmp($event->email, $member_info->email_address ?? '') === 0 && $member_info->allow_mailing === 'Y')
		{
			$email_forwarding = 'M';
			$allow_mailing = 'N';
		}
		else
		{
			$email_forwarding = $was_changed ? 'M' : 'N';
		}

		$oDB = \Rhymix\Framework\DB::getInstance();
		$oDB->begin();
		$output = executeQuery('sociallogin.updateMemberSns', ['member_srl' => $sns_info->member_srl, 'service' => 'apple', 'email_forwarding' => $email_forwarding]);
		if ($output->toBool() && $allow_mailing)
		{
			$output = executeQuery('sociallogin.updateMemberMailing', ['member_srl' => $sns_info->member_srl, 'allow_mailing' => $allow_mailing]);
		}
		if (!$output->toBool())
		{
			$oDB->rollback();
			return false;
		}
		$oDB->commit();
		MemberController::clearMemberCache($sns_info->member_srl);

		return $allow_mailing;
	}

	/**
	 * 코어는 JSON 응답의 상태 코드를 전송하지 않으므로 직접 지정
	 */
	protected function _failNotification(int $status): void
	{
		$this->setHttpStatusCode($status);
		if (!headers_sent())
		{
			http_response_code($status);
		}
	}

	/**
	 * @brief Callback
	 **/
	public function procSocialloginCallback()
	{
		// 서비스 체크. 꺼진 서비스도 관리자가 테스트할 수 있으므로, 사용 여부는 인증 세션을 확인할 수 있을 때 체크
		$service = strval(Context::get('service'));
		if (!self::isSupportedService($service) || !ServiceModel::isRegistered($service))
		{
			throw new InvalidRequest;
		}
		// 라이브러리 체크
		if (!$oDriver = $this->getDriver($service))
		{
			throw new InvalidRequest;
		}

		// Apple은 결과를 POST로 보내므로 세션 쿠키가 전송되는 GET 요청으로 바꾼 후 처리
		if ($service === 'apple' && $_SERVER['REQUEST_METHOD'] === 'POST')
		{
			$oDriver->relayResponse();
		}

		// 사용하지 않는 서비스는 관리자의 연결 테스트만 허용
		$is_test = ($_SESSION['sociallogin_auth']['type'] ?? null) === 'test';
		if (!$is_test && !in_array($service, self::getConfig()->sns_services, true))
		{
			throw new InvalidRequest;
		}

		// 인증 세션 체크
		if (empty($_SESSION['sociallogin_auth']['state']))
		{
			throw new InvalidRequest;
		}

		// 인증을 시작한 서비스의 콜백인지 체크
		if (($_SESSION['sociallogin_auth']['service'] ?? null) !== $service)
		{
			throw new InvalidRequest;
		}

		// 타입 세션 체크
		if (!$type = $_SESSION['sociallogin_auth']['type'])
		{
			throw new InvalidRequest;
		}

		if ($is_test)
		{
			$this->_finishTest($oDriver);
			return;
		}

		// 가입이나 연결을 마치면 세션에서 지워지므로 이동할 주소에 사용할 값을 따로 보관
		$mid = $_SESSION['sociallogin_current']['mid'] = $_SESSION['sociallogin_auth']['mid'];
		$redirect_url = $_SESSION['sociallogin_auth']['redirect'];
		$redirect_url = $redirect_url ? Context::getRequestUri() . '?' . $redirect_url : Context::getRequestUri();

		$failure = null;
		$msg = null;
		try
		{
			// 인증
			$output = $oDriver->authenticate();
			if ($output instanceof BaseObject && !$output->toBool())
			{
				$failure = $output;
			}

			// 인증 세션 제거
			unset($_SESSION['sociallogin_auth']);

			// SNS정보를 가져옴
			if (!$failure)
			{
				$output = $oDriver->getSNSUserInfo();
				if ($output instanceof BaseObject && !$output->toBool())
				{
					$failure = $output;
					// 오류시 토큰 파기 (롤백)
					$oDriver->revokeToken(strval(self::getDriverAuthData($service)->token['access'] ?? ''));
				}
			}

			// 등록 처리
			if (!$failure)
			{
				switch($type)
				{
					case 'register':
						// 콜백을 직접 호출하거나 인증하는 동안 본인 확인이 만료된 경우
						if (!UserModel::isRegisterVerified())
						{
							$failure = self::_createError('msg_register_auth_required');
							break;
						}

						$msg = 'msg_success_sns_register';

						$output = $this->registerSns($oDriver);
						if (!$output->toBool())
						{
							$failure = $output;
						}
						break;
					case 'login':
						// 로그인 후 페이지 이동 (회원 설정 참조). 가입하면 세션에서 mid가 지워지므로 먼저 계산
						$redirect_url = self::getAfterLoginUrl();

						$output = $this->loginSns($oDriver);
						if (!$output->toBool())
						{
							$failure = $output;
						}
						break;
					case 'recheck':
						$recheckBool = $this->reCheckSns($oDriver, $type);
						if(!$recheckBool)
						{
							$failure = self::_createError('msg_invalid_sns_account');
						}

						$target = $_SESSION['sociallogin_target'] ?? '';
						if($target === 'dispMemberModifyPassword')
						{
							$redirect_url = getNotEncodedUrl('', 'mid', self::getMemberMid(), 'act', 'dispSocialloginMemberModifyPassword');
						}
						elseif($target === 'dispMemberLeave')
						{
							// 탈퇴는 가입할 때 사용한 SNS로 인증한 경우에만 허용
							if($recheckBool && in_array($service, array_column(UserModel::getSignupSnsList($this->user->member_srl), 'service'), true))
							{
								$_SESSION['sociallogin_leave_auth'] = ['member_srl' => $this->user->member_srl, 'time' => time()];
							}
							else
							{
								$failure = self::_createError('msg_invalid_sns_account');
							}
							$redirect_url = getNotEncodedUrl('', 'mid', self::getMemberMid(), 'act', 'dispSocialloginMemberLeave');
						}
						else
						{
							$redirect_url = getNotEncodedUrl('', 'mid', self::getMemberMid(), 'act', $target);
						}

						break;
					default:
						$failure = self::_createError('msg_not_exist_type');
						break;
				}
			}
		}
		catch (\Throwable $e)
		{
			$this->_logAuthResult($type, $service, $service, $e);
			throw $e;
		}

		// 로그 기록
		$this->_logAuthResult($type, $service, $service, $failure, $msg);

		// 오류
		if ($failure)
		{
			throw new Exception($failure->getMessage());
		}

		if ($msg)
		{
			$this->setMessage($msg);
		}

		if ($type == 'register')
		{
			$this->setRedirectUrl(getNotEncodedUrl('', 'mid', $mid, 'act', 'dispSocialloginSnsManage'));
		}
		elseif ($type == 'recheck')
		{
			unset($_SESSION['sociallogin_target']);
			$this->setRedirectUrl($redirect_url);
		}
		else
		{
			if (!$this->getRedirectUrl())
			{
				$this->setRedirectUrl($redirect_url);
			}
		}
	}

	/**
	 * Google One Tap에 사용할 nonce 발급. 여러 탭을 열어도 사용할 수 있도록 로그인에 사용하기 전까지 같은 값을 유지
	 *
	 * 비로그인 페이지가 캐시되어도 문제가 없도록 페이지에 넣지 않고 따로 요청
	 */
	public function procSocialloginGoogleOneTapNonce()
	{
		if ($this->user->isMember() || !ConfigModel::isGoogleOneTapAvailable())
		{
			throw new InvalidRequest;
		}

		$this->add('nonce', $_SESSION['sociallogin_one_tap_nonce'] ??= \Rhymix\Framework\Security::getRandom(64, 'alnum'));
	}

	/**
	 * Google One Tap에서 받은 ID 토큰으로 로그인 또는 가입 (AJAX)
	 */
	public function procSocialloginGoogleOneTap()
	{
		if ($this->user->isMember())
		{
			throw new Exception('already_logged');
		}
		if (!ConfigModel::isGoogleOneTapAvailable())
		{
			throw new InvalidRequest;
		}

		// 같은 토큰을 다시 사용할 수 없도록 검증 결과와 관계없이 nonce를 제거
		$nonce = $_SESSION['sociallogin_one_tap_nonce'] ?? '';
		unset($_SESSION['sociallogin_one_tap_nonce']);

		// 로그인을 시작하지 않은 요청으로 인증 기록이 쌓이지 않도록, nonce가 없으면 기록하지 않고 중단
		if ($nonce === '')
		{
			throw new Exception('sociallogin.msg_google_one_tap_failed');
		}

		$oDriver = $this->getDriver('google');
		$credential = Context::get('credential');
		try
		{
			$output = $oDriver->authenticateOneTap(is_string($credential) ? $credential : '', $nonce);
			if ($output->toBool())
			{
				// 추가 정보를 입력하고 가입을 마친 후 이동할 주소에 사용
				$current_mid = Context::get('current_mid');
				$_SESSION['sociallogin_current']['mid'] = is_string($current_mid) ? $current_mid : '';

				$request_method = Context::getRequestMethod();
				try
				{
					$output = $this->loginSns($oDriver);
				}
				finally
				{
					// 가입 처리 중 POST로 바뀐 요청 방식을 되돌려야 JSON으로 응답할 수 있음
					Context::setRequestMethod($request_method);
				}
			}
		}
		catch (\Throwable $e)
		{
			$this->_logAuthResult('login', 'google', 'google One Tap', $e);
			throw $e;
		}

		// 로그 기록
		$this->_logAuthResult('login', 'google', 'google One Tap', $output->toBool() ? null : $output);

		if (!$output->toBool())
		{
			throw new Exception($output->getMessage());
		}

		// 약관 동의 등 추가 절차가 없고 로그인 후 이동할 주소도 설정하지 않았으면, 보고 있던 페이지를 새로고침하도록 비워 둠
		if (!$this->getRedirectUrl() && $after_login_url = MemberModel::getMemberConfig()->after_login_url ?? '')
		{
			$this->setRedirectUrl($after_login_url);
		}
	}

	/**
	 * 인증 기록에 남길 오류 코드를 붙인 오류. 언어 키를 오류 코드로 사용
	 */
	protected static function _createError(string $error_code): BaseObject
	{
		return (new BaseObject(-1, 'sociallogin.' . $error_code))->add('log_error_code', $error_code);
	}

	/**
	 * 로그인, 등록, 재인증의 결과를 기록
	 *
	 * @param string $sns 기록의 내용에 표시할 이름
	 * @param BaseObject|\Throwable|null $failure 실패한 처리 결과 또는 예외. 성공했으면 null
	 */
	protected function _logAuthResult(string $type, string $service, string $sns, ?object $failure, ?string $msg = null): void
	{
		$info = new \stdClass;
		$info->type = $type;
		$info->service = $service;
		$info->sns = $sns;
		$info->msg = $msg;
		$info->result = self::RESULT_SUCCESS;
		if ($failure)
		{
			// 라이브러리나 PHP의 예외, DB 오류에는 요청 내용이나 쿼리가 들어 있을 수 있으므로 종류만 기록
			$is_message_safe = ($failure instanceof BaseObject || $failure instanceof Exception) && !($failure instanceof DBError) && !($failure instanceof DBResultHelper);
			$info->msg = $is_message_safe ? $failure->getMessage() : get_class($failure);
			$info->result = ($failure instanceof BaseObject ? $failure->get('log_result') : null) ?: self::RESULT_ERROR;

			// BaseObject의 문구는 이미 번역되어 있으므로, 회원 모듈처럼 오류 코드를 붙이지 않은 곳의 오류는 처리 종류로 구분
			$info->error_code = self::normalizeErrorCode(match (true)
			{
				$failure instanceof BaseObject => $failure->get('log_error_code'),
				$failure instanceof InvalidRequest => 'invalid_request',
				default => $info->msg,
			}, $type . '_failed');
		}
		self::logRecord($this->act, $info);
	}

	/**
	 * 관리자의 연결 테스트 결과를 세션에 저장하고 테스트 화면으로 이동. 가입, 로그인, 연결은 하지 않음
	 *
	 * 카카오처럼 토큰을 파기하면 앱 연결까지 끊는 서비스가 있으므로, 관리자의 기존 연결이 끊기지 않도록 토큰은 파기하지 않고 버리기만 함
	 *
	 * @param $oDriver \Rhymix\Modules\Sociallogin\Drivers\Base
	 */
	protected function _finishTest($oDriver): void
	{
		if (!$this->user->isAdmin())
		{
			unset($_SESSION['sociallogin_auth']);
			throw new \Rhymix\Framework\Exceptions\NotPermitted;
		}

		$service = $oDriver->getService();
		$previous_auth_data = self::getDriverAuthData($service);
		unset($_SESSION['sociallogin_driver_auth'][$service]);

		$result = ['service' => $service, 'failed_step' => '', 'error' => '', 'detail' => '', 'profile' => []];
		try
		{
			$result['failed_step'] = 'login';
			$output = $oDriver->authenticate();
			if (!($output instanceof BaseObject) || $output->toBool())
			{
				$result['failed_step'] = 'profile';
				$output = $oDriver->getSNSUserInfo();
			}

			if ($output instanceof BaseObject && !$output->toBool())
			{
				$result['error'] = lang($output->getMessage());
				$result['detail'] = $oDriver->getLastError();
			}
			else
			{
				$result['failed_step'] = '';
				$result['profile'] = ServiceModel::getTestProfile($oDriver);
			}
		}
		catch (\Throwable $e)
		{
			$result['error'] = lang('sociallogin.msg_errer_api_connect');
			$result['detail'] = mb_substr($e->getMessage(), 0, 300);
		}

		unset($_SESSION['sociallogin_auth'], $_SESSION['sociallogin_driver_auth'][$service]);
		if ($previous_auth_data)
		{
			$_SESSION['sociallogin_driver_auth'][$service] = $previous_auth_data;
		}

		$_SESSION['sociallogin_test_result'] = $result;
		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminServiceTest', 'service', $service, 'tested', 'Y'));
	}

	/**
	 * @brief SNS 등록
	 * @param $oDriver \Rhymix\Modules\Sociallogin\Drivers\Base
	 * @param null $member_srl
	 * @param false $login
	 * @return BaseObject|object|self
	 */
	public function registerSns($oDriver, $member_srl = null, $login = false)
	{
		if (!$member_srl)
		{
			$member_srl = Context::get('logged_info')->member_srl ?? null;
		}
		$config = self::getConfig();
		if ($config->sns_login != 'Y' && !$member_srl)
		{
			throw new Exception('msg_not_sns_login');
		}

		$service = $oDriver->getService();

		$serviceAccessData = self::getDriverAuthData($service);
		$id = $serviceAccessData->profile['sns_id'];
		if (!$id)
		{
			throw new Exception('msg_errer_api_connect');
		}

		// SNS ID 조회
		if (($sns_info = UserModel::getMemberSnsById($id, $service)) && $sns_info->member_srl)
		{
			throw new Exception('msg_already_registed_sns');
		}

		/** @var memberModel $oMemberModel */
		$oMemberModel = memberModel::getInstance();

		// 중복 이메일 계정이 있으면 소셜로그인 중단.
		if (!$member_srl && ($email = $serviceAccessData->profile['email_address']) && empty($_SESSION['sociallogin_confirm_email']))
		{
			if ($member_srl = $oMemberModel->getMemberSrlByEmailAddress($email))
			{
				if ($oMemberModel->getMemberInfoByMemberSrl($member_srl)->member_srl)
				{
					throw new Exception('msg_can_not_sns_login_by_email');
				}
			}
		}

		// 회원 가입 진행
		if (!$member_srl)
		{
			$password = \Rhymix\Framework\Password::getRandomPassword(13);
			$nick_name = preg_replace('/[\pZ\pC]+/u', '', $serviceAccessData->profile['user_name']);

			if ($oMemberModel->getMemberSrlByNickName($nick_name))
			{
				$nick_name = $nick_name . date('is');
			}

			$member_config = $oMemberModel::getMemberConfig();

			$boolRequired = false;

			foreach ($member_config->signupForm as $item)
			{
				if($item->name == 'user_id')
				{
					continue;
				}
				if($item->name == 'email_address')
				{
					continue;
				}
				if($item->name == 'password')
				{
					continue;
				}
				if($item->name == 'user_name')
				{
					continue;
				}
				if($item->name == 'nick_name')
				{
					continue;
				}
				if($item->required)
				{
					$boolRequired = true;
					break;
				}
			}

			if (ConfigModel::isPhoneVerificationRequired())
			{
				$boolRequired = true;
			}

			// SNS에서 이메일 주소를 제공하지 않으면 직접 입력받고, 인증되지 않은 주소를 검증하도록 설정했으면 인증코드로 확인
			$email_trusted = $oDriver->isEmailVerified() || !ConfigModel::isEmailVerificationEnabled();
			if (!$email || !$email_trusted)
			{
				$boolRequired = true;
			}

			// 가입 캡차를 사용하면 가입 화면에서 확인
			if (\SpamfilterModel::isCaptchaEnabled('signup'))
			{
				$boolRequired = true;
			}

			// 사용 중인 약관이 있으면 자동으로 동의 처리하지 않고 약관 동의 화면에서 직접 동의를 받음
			$agreements = AgreementModel::getActiveAgreements();
			if ($agreements)
			{
				$boolRequired = true;
			}

			// 미리 소셜 내용 기록.
			$_SESSION['tmp_sociallogin_input_add_info'] = $oDriver->getSocial();
			$_SESSION['tmp_sociallogin_input_add_info']['nick_name'] = $nick_name;

			if($email)
			{
				$_SESSION['tmp_sociallogin_input_add_info']['email_address'] = $email;
				$_SESSION['tmp_sociallogin_input_add_info']['email_trusted'] = $email_trusted;
			}
			// 프로필 이미지를 위한 임시 파일 생성
			if ($oDriver->getProfileImage())
			{
				if (($tmp_dir = 'files/cache/tmp/') && !is_dir($tmp_dir))
				{
					FileHandler::makeDir($tmp_dir);
				}

				// 이미지 종류는 회원 모듈에서 파일 내용으로 판별하므로, 외부 주소에 있는 확장자를 그대로 사용하지 않음
				$randomString = \Rhymix\Framework\Security::getRandom(32);
				$tmp_file = "{$tmp_dir}{$randomString}profile.tmp";

				// 검증하지 않은 주소로 이동하지 않도록 리다이렉트를 따라가지 않고, 5MB를 넘으면 중단
				$response = \Rhymix\Framework\HTTP::download($oDriver->getProfileImage(), $tmp_file, 'GET', null, [], [], [
					'timeout' => 3,
					'allow_redirects' => false,
					'progress' => function($total, $downloaded) {
						if (max($total, $downloaded) > self::PROFILE_IMAGE_MAX_SIZE)
						{
							throw new \Rhymix\Framework\Exception('profile image is too large');
						}
					},
				]);
				if ($response->getStatusCode() === 200 && is_file($tmp_file) && filesize($tmp_file) <= self::PROFILE_IMAGE_MAX_SIZE)
				{
					$_SESSION['tmp_sociallogin_input_add_info']['profile_dir'] = $tmp_file;
				}
				elseif (file_exists($tmp_file))
				{
					FileHandler::removeFile($tmp_file);
				}
			}

			$extend = $oDriver->getProfileExtend();

			// 회원 정보에서 추가 입력할 데이터가 있을경우 세션값에 소셜정보 입력 후 회원가입 항목으로 이동
			if ($boolRequired)
			{
				$args = new \stdClass;
				$args->refresh_token = $serviceAccessData->token['refresh'];
				$args->access_token = $serviceAccessData->token['access'];
				$args->profile_url = $serviceAccessData->profile['url'];
				$args->profile_image = $serviceAccessData->profile['profile_image'];
				$args->email = $serviceAccessData->profile['email_address'];
				$args->name = $serviceAccessData->profile['user_name'];
				$args->service_id = $serviceAccessData->profile['sns_id'];
				$args->nick_name = $serviceAccessData->profile['nick_name'] ?: $serviceAccessData->profile['user_name'];
				$args->service = $service;
				$args->homepage = $extend->homepage;
				$args->blog = $extend->blog;
				$args->birthday = $extend->birthday;
				$args->gender = $extend->gender;
				$args->age = $extend->age;
				$args->phone_number = $extend->phone_number;
				$args->user_name = $extend->user_name;

				//TODO (BjRambo) :check again, why save to sessionData?
				$_SESSION['sociallogin_access_data'] = $args;
				return $this->setRedirectUrl(getNotEncodedUrl('', 'mid', self::getMemberMid(), 'act', $agreements ? 'dispSocialloginMemberAgreement' : 'dispSocialloginMemberSignup', 'service', $oDriver->getService()));
			}

			Context::setRequestMethod('POST');
			Context::set('password', $password, true);
			Context::set('nick_name', $nick_name, true);
			Context::set('user_name', $extend->user_name ?: $serviceAccessData->profile['user_name'], true);
			Context::set('email_address', $email, true);

			Context::set('homepage', $extend->homepage, true);
			Context::set('blog', $extend->blog, true);
			Context::set('birthday', $extend->birthday, true);
			Context::set('gender', $extend->gender, true);
			Context::set('age', $extend->age, true);

			// 회원 모듈에 가입 요청
			// try 를 쓰는이유는 회원가입시 어떤 실패가 일어나는 경우 BaseObject으로 리턴하지 않기에 에러를 출력하기 위함입니다.
			try
			{
				$output = getController('member')->procMemberInsert();
			}
			catch (Exception $exception)
			{
				// 리턴시에도 세션값을 비워줘야함
				unset($_SESSION['tmp_sociallogin_input_add_info']);
				// DB 오류는 인증 기록에 문구가 남지 않도록 종류를 유지
				throw $exception instanceof DBError ? $exception : new Exception($exception->getMessage());
			}
			unset($_SESSION['tmp_sociallogin_input_add_info']);

			// 가입 도중 오류가 있다면 즉시 출력
			if (is_object($output) && method_exists($output, 'toBool') && !$output->toBool())
			{
				if ($output->error != -1)
				{
					// 리턴값을 따로 저장.
					$return_output = $output;
				}
				else
				{
					return $output;
				}
			}

			// 가입 완료 체크
			if (!$member_srl = $oMemberModel->getMemberSrlByEmailAddress($email))
			{
				throw new Exception('msg_error_register_sns');
			}

			// 이전 로그인 기록이 있으면 가입 포인트 제거
			if (UserModel::getSnsUser($id, $service))
			{
				Context::set('__point_message__', Context::getLang('PHC_member_register_sns_login'));

				PointController::getInstance()->setPoint($member_srl, 0, 'update');
			}

			// 서명 등록
			if ($extend->signature)
			{
				MemberController::getInstance()->putSignature($member_srl, $extend->signature);
			}
		}
		// 이미 가입되어 있었다면 SNS 등록만 진행
		else
		{
			// 등록하려는 서비스가 이미 등록되어 있을 경우
			if (($sns_info = UserModel::getMemberSnsByService($service, $member_srl)) && $sns_info->member_srl)
			{
				// 로그인에서 등록 요청이 온 경우 SNS 정보 삭제 후 재등록 (SNS ID가 달라졌다고 판단)
				if ($login)
				{
					$args = new \stdClass;
					$args->service = $service;
					$args->member_srl = $member_srl;
					executeQuery('sociallogin.deleteMemberSns', $args);
				}
				else
				{
					throw new InvalidRequest;
				}
			}
		}

		$args = new \stdClass;
		$args->refresh_token = $serviceAccessData->token['refresh'];
		$args->access_token = $serviceAccessData->token['access'];
		$args->profile_url = $serviceAccessData->profile['url'];
		$args->profile_image = $serviceAccessData->profile['profile_image'];
		$args->email = $serviceAccessData->profile['email_address'];
		$args->name = $serviceAccessData->profile['user_name'];
		$args->service_id = $serviceAccessData->profile['sns_id'];
		$args->service = $service;
		$args->member_srl = $member_srl;
		$output = executeQuery('sociallogin.insertMemberSns', self::_removeUnneededData($args));
		if (!$output->toBool())
		{
			return $output;
		}

		// SNS ID 기록 (SNS 정보가 삭제 되더라도 ID는 영구 보관)
		if (!UserModel::getSnsUser($id, $service))
		{
			$output = executeQuery('sociallogin.insertSnsUser', $args);
			if (!$output->toBool())
			{
				return $output;
			}
		}

		self::clearSession();
		// 가입 완료 후 메세지 출력 (메일 인증 메세지)
		if (isset($return_output))
		{
			return $return_output;
		}

		// 로그인한 회원이 SNS를 추가로 연결한 경우는 제외
		if ($login)
		{
			ConfigModel::setLastLoginService($service);
		}

		return new BaseObject();
	}

	/**
	 * @param $member_srl
	 * @param $oDriver \Rhymix\Modules\Sociallogin\Drivers\Base
	 * @return void
	 */
	public function insertMemberSns($member_srl, $oAuthArgs)
	{
		$oAuthArgs->member_srl = $member_srl;
		$return_output = executeQuery('sociallogin.insertMemberSns', self::_removeUnneededData($oAuthArgs));

		// SNS ID 기록 (SNS 정보가 삭제 되더라도 ID는 영구 보관)
		if (!UserModel::getSnsUser($oAuthArgs->service_id, $oAuthArgs->service))
		{
			$output = executeQuery('sociallogin.insertSnsUser', $oAuthArgs);
		}
	}

	/**
	 * DB에 저장하기 전에 가입 후 사용하지 않는 정보를 제거. 기존에 저장된 값은 관리자가 직접 삭제할 때까지 그대로 유지됨
	 */
	protected static function _removeUnneededData(object $args): object
	{
		$args = clone $args;
		unset($args->email, $args->profile_image, $args->profile_info);
		if (empty($args->profile_url))
		{
			unset($args->profile_url);
		}

		// 토큰은 로그인에 필요하지 않으므로 보관하도록 설정한 경우에만 저장
		if (self::getConfig()->store_token !== 'Y')
		{
			unset($args->access_token, $args->refresh_token);
		}
		else
		{
			// 새로 발급되지 않은 토큰(null)은 기존에 저장된 값을 유지하도록 그대로 둠
			$args->access_token = isset($args->access_token) ? TokenModel::encrypt($args->access_token) : null;
			$args->refresh_token = isset($args->refresh_token) ? TokenModel::encrypt($args->refresh_token) : null;
		}

		return $args;
	}

	/**
	 * @brief SNS 로그인
	 * @param $oDriver \Rhymix\Modules\Sociallogin\Drivers\Base
	 * @return BaseObject|object|self
	 */
	public function loginSns($oDriver)
	{
		if (self::getConfig()->sns_login != 'Y')
		{
			throw new Exception('msg_not_sns_login');
		}

		if ($this->user->isMember())
		{
			throw new Exception('already_logged');
		}

		$service = $oDriver->getService();
		$serviceAccessData = self::getDriverAuthData($service);
		if (!$serviceAccessData->profile['sns_id'])
		{
			throw new Exception('msg_errer_api_connect');
		}

		// 이전에 중단된 가입 또는 로그인 정보 제거
		unset($_SESSION['sociallogin_pending_login'], $_SESSION['sociallogin_agreed'], $_SESSION['sociallogin_add_info']);
		unset($_SESSION['sociallogin_access_data'], $_SESSION['tmp_sociallogin_input_add_info'], $_SESSION['sociallogin_email_code']);

		// SNS ID로 회원 검색
		$do_login = false;
		if (($sns_info = UserModel::getMemberSnsById($serviceAccessData->profile['sns_id'], $service)) && $sns_info->member_srl)
		{
			// 탈퇴한 회원이면 삭제후 등록 시도
			if (!($member_info = MemberModel::getMemberInfoByMemberSrl($sns_info->member_srl)) || empty($member_info->member_srl))
			{
				$args = new \stdClass;
				$args->member_srl = $sns_info->member_srl;
				executeQuery('sociallogin.deleteMemberSns', $args);
			}
			// 로그인 허용
			else
			{
				$do_login = true;
			}
		}

		// 검색된 회원으로 로그인 진행
		if ($do_login)
		{
			// 인증 메일
			if ($member_info->denied == 'Y')
			{
				$args = new \stdClass;
				$args->member_srl = $member_info->member_srl;
				$output = executeQuery('member.chkAuthMail', $args);

				if ($output->toBool() && $output->data->count > 0)
				{
					$_SESSION['auth_member_srl'] = $member_info->member_srl;

					return $this->setRedirectUrl(getNotEncodedUrl('', 'act', 'dispMemberResendAuthMail'), (new BaseObject(-1, 'msg_user_not_confirmed'))->add('log_error_code', 'msg_user_not_confirmed'));
				}
			}

			// 로그인시마다 SNS 회원 정보 갱신
			$args = new \stdClass;
			$args->refresh_token = $serviceAccessData->token['refresh'];
			$args->access_token = $serviceAccessData->token['access'];
			$args->profile_url = $serviceAccessData->profile['url'];
			$args->profile_image = $serviceAccessData->profile['profile_image'];
			$args->email = $serviceAccessData->profile['email_address'];
			if($service !== 'apple')
			{
				$args->name = $serviceAccessData->profile['user_name'];
			}
			$args->service = $oDriver->getService();
			$args->member_srl = $member_info->member_srl;

			// 새로운 약관이 있으면 동의를 받을 때까지 로그인을 보류 (차단된 회원은 그대로 진행하여 회원 모듈의 안내를 표시)
			if ($member_info->denied !== 'Y' && substr($member_info->limit_date ?? '', 0, 8) < date('Ymd') && AgreementModel::getPendingAgreements($member_info->member_srl))
			{
				$_SESSION['sociallogin_pending_login'] = ['member_srl' => $member_info->member_srl, 'sns_args' => $args, 'time' => time()];
				return $this->setRedirectUrl(getNotEncodedUrl('', 'mid', self::getMemberMid(), 'act', 'dispSocialloginMemberAgreement'));
			}

			$output = $this->completeLogin($member_info, $args);
			if (!$output->toBool())
			{
				return $output;
			}
		}
		// 검색된 회원이 없을 경우 SNS 등록(가입) 요청
		else
		{
			$output = $this->registerSns($oDriver, null, true);
			if (!$output->toBool())
			{
				return $output;
			}
		}

		return new BaseObject();
	}

	/**
	 * SNS 인증과 약관 동의를 마친 회원의 로그인 처리
	 * @param object $member_info
	 * @param object $sns_args 갱신할 SNS 회원 정보
	 * @return BaseObject
	 */
	public function completeLogin($member_info, $sns_args)
	{
		// 계정 아이디 셋팅
		if (getModel('member')->getMemberConfig()->identifier == 'email_address')
		{
			$user_id = $member_info->email_address;
		}
		else
		{
			$user_id = $member_info->user_id;
		}

		// 회원 모듈에 로그인 요청
		$output = getController('member')->doLogin($user_id, '', self::getConfig()->sns_keep_signed == 'Y' ? true : false);
		if (!$output->toBool())
		{
			return $output;
		}

		// SNS 세션 등록
		$_SESSION['sns_login'] = $sns_args->service;
		ConfigModel::setLastLoginService($sns_args->service);

		return executeQuery('sociallogin.updateMemberSns', self::_removeUnneededData($sns_args));
	}

	/**
	 * @brief SNS recheck
	 * @param $oDriver \Rhymix\Modules\Sociallogin\Drivers\Base
	 * @return Bool
	 */
	public function reCheckSns($oDriver, $type = 'recheck')
	{
		if (!$this->user->isMember())
		{
			throw new InvalidRequest;
		}

		$service = $oDriver->getService();
		$serviceAccessData = self::getDriverAuthData($service);
		if (!$serviceAccessData->profile['sns_id'])
		{
			throw new Exception('msg_errer_api_connect');
		}

		// SNS ID로 회원 검색
		$isCheck = false;
		if (($sns_info = UserModel::getMemberSnsById($serviceAccessData->profile['sns_id'], $service)) && $sns_info->member_srl)
		{
			if($sns_info->service_id == $serviceAccessData->profile['sns_id'] && $sns_info->member_srl == $this->user->member_srl)
			{
				$isCheck = true;
			}
		}

		if(!$isCheck)
		{
			return false;
		}

		if($type == 'recheck')
		{
			// SNS 추가 연결을 위한 본인 확인은 비밀번호 변경이나 회원정보 수정에 사용할 수 없도록 따로 기록
			if (($_SESSION['sociallogin_target'] ?? '') === 'dispSocialloginSnsManage')
			{
				$_SESSION['sociallogin_register_auth'] = ['member_srl' => $this->user->member_srl, 'time' => time()];
			}
			else
			{
				$_SESSION['rechecked_password_step'] = 'VALIDATE_PASSWORD';
				$_SESSION['sociallogin_recheck_time'] = time();
			}
		}

		return true;
	}

	/**
	 * replace to signup argument.
	 * @param $args
	 * @return object
	 */
	public function replaceSignUpFormBySocial($args)
	{
		$socialLoginUserData = self::getSocialSignUpUserData();

		if($socialLoginUserData)
		{
			$args->nick_name = $args->user_name = $socialLoginUserData->nick_name;
			$args->email_address = $socialLoginUserData->email_address;
		}

		unset($args->user_id);

		// 원래 설정한 비밀번호가 없을 경우 또는 회원가입창으로 넘어가서 정보를 입력 한 경우 해당 password을 새롭게 생성
		if(empty($args->password) || empty($args->password2))
		{
			$args->password = $args->password2 = \Rhymix\Framework\Password::getRandomPassword(13);
		}
		// 원래 설정한 비밀번호가 잇다면 그 비밀번호를 그대로 사용
		else
		{
			$args->password2 = $args->password;
		}

		return $args;
	}

	/**
	 * 소셜 로그인에 필요한 정보를 세션에서 가져옴
	 * @return false|stdClass
	 */
	public static function getSocialSignUpUserData()
	{
		if(isset($_SESSION['tmp_sociallogin_input_add_info']))
		{
			$return_object = new \stdClass();
			$return_object->nick_name = $_SESSION['tmp_sociallogin_input_add_info']['nick_name'];
			$return_object->email_address = $_SESSION['tmp_sociallogin_input_add_info']['email_address'] ?? null;

			return $return_object;
		}
		else
		{
			return false;
		}
	}

	/**
	 * @param $oDriver \Rhymix\Modules\Sociallogin\Drivers\Base
	 * @param $sns_info
	 * @param bool $db
	 */
	public static function setAvailableAccessToken($oDriver, $sns_info, $db = true)
	{
		// 새로고침 토큰이 없을 경우 그대로 넣기
		if (!$sns_info->refresh_token)
		{
			$tokenData = [];
			$tokenData['access'] = $sns_info->access_token;

			return $tokenData;
		}

		// 토큰 새로고침
		$tokenData = $oDriver->refreshToken($sns_info->refresh_token);

		// [실패] 이전 토큰 그대로 넣기
		if (!$tokenData['access'])
		{
			$tokenData['access'] = $sns_info->access_token;
		}
		// [성공] 새로고침된 토큰을 DB에 저장
		else if ($db)
		{
			$args = new \stdClass;
			$args->access_token = TokenModel::encrypt($tokenData['access']);
			// 새로고침 토큰이 새로 발급되지 않았다면 기존 토큰 유지
			$args->refresh_token = TokenModel::encrypt(($tokenData['refresh'] ?? '') ?: $sns_info->refresh_token);
			$args->service = $oDriver->getService();
			$args->member_srl = $sns_info->member_srl;

			executeQuery('sociallogin.updateMemberSns', $args);
		}

		return $tokenData;
	}
}
