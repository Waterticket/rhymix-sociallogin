<?php

namespace Rhymix\Modules\Sociallogin\Models;

use MemberModel;
use Rhymix\Framework\Exception;
use Rhymix\Framework\Exceptions\InvalidRequest;
use Rhymix\Framework\Session;
use Rhymix\Modules\Sociallogin\Base;

class Agreement extends Base
{
	/**
	 * 약관 동의를 기다리는 로그인의 유효 시간 (초)
	 */
	public const PENDING_LOGIN_LIFETIME = 1800;

	/**
	 * 회원 모듈에서 사용 중인 약관 목록 (약관 번호 => 약관)
	 */
	public static function getActiveAgreements(): array
	{
		return array_filter(MemberModel::getMemberConfig()->agreements, function($agreement) {
			return $agreement->type !== 'disabled';
		});
	}

	/**
	 * 회원이 아직 응답하지 않은 약관 목록 (필수 약관은 동의하지 않은 경우도 포함)
	 */
	public static function getPendingAgreements(int $member_srl): array
	{
		$output = executeQueryArray('sociallogin.getMemberAgreed', ['member_srl' => $member_srl]);
		if (!$output->toBool())
		{
			throw new \Rhymix\Framework\Exceptions\QueryError($output->getMessage());
		}
		$agreed = array_column($output->data, 'agreed', 'agreement_sequence');

		return array_filter(self::getActiveAgreements(), function($agreement, $i) use($agreed) {
			return !isset($agreed[$i]) || ($agreement->type === 'required' && $agreed[$i] !== 'Y');
		}, ARRAY_FILTER_USE_BOTH);
	}

	/**
	 * 현재 진행 중인 SNS 가입 또는 로그인에서 동의를 받아야 하는 약관 목록
	 */
	public static function getSessionAgreements(): array
	{
		if (Session::getMemberSrl())
		{
			throw new Exception('already_logged');
		}

		if ($pending_login = $_SESSION['sociallogin_pending_login'] ?? null)
		{
			if ($pending_login['time'] < time() - self::PENDING_LOGIN_LIFETIME)
			{
				self::clearSession();
				throw new Exception('msg_agreement_expired');
			}
			return self::getPendingAgreements($pending_login['member_srl']);
		}

		if (empty($_SESSION['sociallogin_access_data']) || empty($_SESSION['tmp_sociallogin_input_add_info']))
		{
			throw new InvalidRequest;
		}
		return self::getActiveAgreements();
	}
}
