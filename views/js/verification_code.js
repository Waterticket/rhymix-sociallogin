/* SNS 가입 화면의 이메일 및 전화번호 인증코드 발송과 확인 */
document.addEventListener('DOMContentLoaded', function() {
	function setup(name, fields, sendAct, confirmAct) {
		const area = document.querySelector('[data-' + name + '-code]');
		if (!area) {
			return;
		}

		const form = area.querySelector('[data-' + name + '-code-form]');
		const code = form.querySelector('input');
		const sendButton = area.querySelector('[data-' + name + '-code-send]');
		const confirmButton = area.querySelector('[data-' + name + '-code-confirm]');
		const message = document.querySelector('[data-' + name + '-code-message]');
		const inputs = fields.map(function(id) {
			return document.getElementById(id);
		}).filter(Boolean);
		let sent = {};

		function request(act, params, callback) {
			// 발송과 확인이 겹치면 이전 코드로 확인될 수 있으므로 함께 잠금
			sendButton.disabled = confirmButton.disabled = true;
			window.exec_json(act, Object.assign({}, params), function(data) {
				sendButton.disabled = confirmButton.disabled = false;
				message.textContent = data.message;
				callback();
			}, function() {
				sendButton.disabled = confirmButton.disabled = false;
			});
		}

		sendButton.addEventListener('click', function() {
			const params = {};
			for (const input of inputs) {
				if (!input.reportValidity()) {
					return;
				}
				params[input.name] = input.value;
			}
			request(sendAct, params, function() {
				sent = params;
				sendButton.textContent = sendButton.dataset.resend || sendButton.textContent;
				form.hidden = false;
				code.value = '';
				code.focus();
			});
		});

		confirmButton.addEventListener('click', function() {
			request(confirmAct, { code: code.value.trim() }, function() {
				// 코드를 받은 뒤 입력란을 고쳤더라도 실제로 인증한 값으로 되돌림
				inputs.forEach(function(input) {
					input.value = sent[input.name];
					if (input.tagName === 'SELECT') {
						input.style.display = 'none';
					} else {
						input.readOnly = true;
					}
				});
				// 스킨의 CSS가 hidden 속성보다 우선할 수 있으므로 제거
				area.remove();
			});
		});

		// 엔터 키를 눌렀을 때 가입 양식이 제출되지 않도록 함
		code.addEventListener('keydown', function(event) {
			if (event.key === 'Enter') {
				event.preventDefault();
				if (!confirmButton.disabled) {
					confirmButton.click();
				}
			}
		});
	}

	setup('email', ['email_address'], 'sociallogin.procSocialloginSendEmailCode', 'sociallogin.procSocialloginConfirmEmailCode');
	setup('phone', ['phone_country', 'phone_number'], 'member.procMemberSendVerificationSMS', 'member.procMemberConfirmVerificationSMS');
});
