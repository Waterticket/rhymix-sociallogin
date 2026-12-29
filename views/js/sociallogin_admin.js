/* 소셜로그인 관리자 화면 */
document.addEventListener('DOMContentLoaded', function() {
	const root = document.querySelector('.sl-admin');
	if (!root) {
		return;
	}

	/* 삭제하기 전에 확인 */
	root.querySelectorAll('form[data-confirm]').forEach(function(form) {
		form.addEventListener('submit', function(event) {
			if (!window.confirm(form.dataset.confirm)) {
				event.preventDefault();
			}
		});
	});

	/* 서비스 선택 창 */
	root.querySelectorAll('[data-dialog]').forEach(function(button) {
		const dialog = document.getElementById(button.dataset.dialog);
		button.addEventListener('click', function() {
			dialog.showModal();
		});
	});
	root.querySelectorAll('dialog').forEach(function(dialog) {
		dialog.addEventListener('click', function(event) {
			// 창 바깥(배경)을 눌렀을 때도 닫음
			const rect = dialog.getBoundingClientRect();
			const outside = event.target === dialog && (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom);
			if (outside || event.target.closest('[data-dialog-close]')) {
				dialog.close();
			}
		});
	});

	/* 설치 가이드 */
	const setupGuide = root.querySelector('[data-setup-guide]');
	if (setupGuide) {
		initSetupGuide(setupGuide);
	}

	/* 저장되지 않은 수정 사항 안내 */
	root.querySelectorAll('form[data-unsaved]').forEach(initUnsavedNotice);

	/* 서비스 사용 여부 저장. 실패해도 바꾼 스위치가 그대로 남도록 AJAX로 전송 */
	const serviceUsage = document.getElementById('service_usage');
	if (serviceUsage) {
		initServiceUsage(serviceUsage);
	}

	/* 주소와 코드 복사 */
	root.querySelectorAll('[data-copy]').forEach(function(button) {
		const label = button.textContent;
		button.addEventListener('click', function() {
			const input = document.getElementById(button.dataset.copy);
			input.select();
			// 보안 연결이 아니면 navigator.clipboard를 사용할 수 없음
			(navigator.clipboard ? navigator.clipboard.writeText(input.value) : Promise.reject()).catch(function() {
				if (!document.execCommand('copy')) {
					throw new Error('copy failed');
				}
			}).then(function() {
				button.textContent = button.dataset.copied;
				window.setTimeout(function() {
					button.textContent = label;
				}, 1500);
			}, function() {
				// 주소가 선택되어 있으므로 직접 복사할 수 있음
			});
		});
	});

	/* 시크릿 표시 */
	root.querySelectorAll('[data-reveal]').forEach(function(button) {
		const label = button.textContent;
		button.addEventListener('click', function() {
			const input = document.getElementById(button.dataset.reveal);
			input.type = input.type === 'password' ? 'text' : 'password';
			button.textContent = input.type === 'password' ? label : button.dataset.hide;
		});
	});

	const appleFileCheck = document.getElementById('apple_file_check');
	if (appleFileCheck) {
		checkAppleFile(appleFileCheck);
	}

	const googleClientJson = document.getElementById('google_client_json');
	if (googleClientJson) {
		initGoogleClientJson(googleClientJson);
	}

	const wizard = root.querySelector('[data-wizard]');
	if (wizard) {
		initWizard(wizard, document.getElementById('oidc_discover') ? initOidcForm(wizard) : null);
	}
	const serviceTest = document.getElementById('service_test');
	if (serviceTest) {
		initServiceTest(serviceTest);
	}

	function getErrorMessage(data, element) {
		return data && data.error && data.message ? data.message : element.dataset.failed;
	}

	function initSetupGuide(guide) {
		const tabs = Array.from(guide.querySelectorAll('[role="tab"]'));
		const card = guide.querySelector('.sla-guide');
		// 상단 탭에 있어 root 밖에 있음
		const reopenForm = document.querySelector('.sla-guide-reopen');
		const error = guide.querySelector('[data-error]');

		// 테스트 단계를 보는 동안 서비스 목록의 테스트 버튼을 강조
		function syncHighlight() {
			root.classList.toggle('is-guide-test', !card.hidden && document.getElementById('guide_tab_test').getAttribute('aria-selected') === 'true');
		}
		syncHighlight();

		function select(index) {
			tabs.forEach(function(tab, i) {
				tab.setAttribute('aria-selected', i === index ? 'true' : 'false');
				tab.tabIndex = i === index ? 0 : -1;
				document.getElementById(tab.getAttribute('aria-controls')).hidden = i !== index;
			});
			syncHighlight();
		}
		tabs.forEach(function(tab, i) {
			tab.addEventListener('click', function() {
				select(i);
			});
			tab.addEventListener('keydown', function(event) {
				const target = { ArrowLeft: i - 1, ArrowRight: i + 1, Home: 0, End: tabs.length - 1 }[event.key];
				if (target === undefined || event.altKey || event.ctrlKey || event.metaKey) {
					return;
				}
				event.preventDefault();
				const index = (target + tabs.length) % tabs.length;
				select(index);
				tabs[index].focus();
			});
		});

		// 저장하지 않은 설정이 사라지지 않도록 새로고침하지 않고 AJAX로 전송
		function submitWithAjax(form, callback) {
			const button = form.querySelector('[type="submit"]');
			// 코어가 3초 동안 비활성화하면 바로 다시 누를 수 없으므로 제외 (중복 전송은 아래에서 방지)
			button.addEventListener('click', function(event) {
				event.stopPropagation();
			});
			form.addEventListener('submit', function(event) {
				event.preventDefault();
				if (button.disabled) {
					return;
				}
				button.disabled = true;
				error.hidden = true;
				Rhymix.ajax(null, new FormData(form), function(data) {
					button.disabled = false;
					callback(data);
				}, function(data) {
					button.disabled = false;
					error.textContent = getErrorMessage(data, error);
					error.hidden = false;
				});
			});
		}

		const spotlight = guide.querySelector('[data-spotlight]');
		const tabTools = document.querySelector('[data-tab-tools]');

		function placeSpotlight() {
			const ring = spotlight.querySelector('[data-spotlight-ring]');
			const tip = spotlight.querySelector('[data-spotlight-tip]');
			const rect = tabTools.getBoundingClientRect();
			ring.style.top = (rect.top - 4) + 'px';
			ring.style.left = (rect.left - 10) + 'px';
			ring.style.width = (rect.width + 20) + 'px';
			ring.style.height = (rect.height + 8) + 'px';

			const center = rect.left + rect.width / 2;
			const left = Math.max(16, Math.min(center - tip.offsetWidth / 2, window.innerWidth - tip.offsetWidth - 16));
			tip.style.top = (rect.bottom + 14) + 'px';
			tip.style.left = left + 'px';
			spotlight.querySelector('[data-spotlight-arrow]').style.left = (center - left) + 'px';
		}

		// 화면을 어둡게 하고 상단 탭의 설치 안내와 사용 설명서만 밝게 표시
		function showSpotlight() {
			// 좁은 화면에서는 탭을 가로로 스크롤해야 보임
			tabTools.scrollIntoView({ behavior: 'auto', block: 'nearest', inline: 'end' });
			// 관리자 화면의 상단 메뉴까지 덮도록 최상위 레이어에 표시
			spotlight.showModal();
			placeSpotlight();
			window.addEventListener('resize', placeSpotlight);
			// 탭 안에서 스크롤한 경우도 확인
			window.addEventListener('scroll', placeSpotlight, true);
		}

		spotlight.addEventListener('click', function() {
			spotlight.close();
		});
		// Esc는 브라우저가 처리
		spotlight.addEventListener('keydown', function(event) {
			if (event.key === 'Tab') {
				// 안에 이동할 곳이 없으므로 초점이 밖으로 나가지 않게 함
				event.preventDefault();
			} else if (event.key === 'Enter' || event.key === ' ') {
				event.preventDefault();
				spotlight.close();
			}
		});
		spotlight.addEventListener('close', function() {
			window.removeEventListener('resize', placeSpotlight);
			window.removeEventListener('scroll', placeSpotlight, true);
			reopenForm.querySelector('[type="submit"]').focus();
		});

		document.querySelectorAll('form[data-guide-toggle]').forEach(function(form) {
			submitWithAjax(form, function(data) {
				card.hidden = data.hidden;
				reopenForm.hidden = !data.hidden;
				syncHighlight();
				if (data.hidden && form.dataset.guideSpotlight === 'Y') {
					showSpotlight();
					return;
				}
				// 누른 버튼이 사라지므로 새로 표시된 영역으로 초점을 옮김
				(data.hidden ? reopenForm.querySelector('[type="submit"]') : card.querySelector('h2')).focus();
			});
		});

		// 누른 버튼이 사라지므로 이동한 단계의 탭으로 초점을 옮김
		function moveTo(step) {
			const tab = document.getElementById('guide_tab_' + step);
			select(tabs.indexOf(tab));
			tab.focus();
		}

		guide.querySelectorAll('[data-guide-prev]').forEach(function(button) {
			button.addEventListener('click', function() {
				moveTo(button.dataset.guidePrev);
			});
		});

		guide.querySelectorAll('form[data-guide-complete]').forEach(function(form) {
			submitWithAjax(form, function(data) {
				// 완료를 취소하면 그 뒤의 단계도 함께 취소되므로 모두 다시 표시
				['test', 'buttons'].forEach(function(step) {
					const tab = document.getElementById('guide_tab_' + step);
					const number = tab.querySelector('.sla-step-no');
					const done = data.done_steps.includes(step);
					tab.classList.toggle('is-done', done);
					tab.querySelector('.sla-sr-only').hidden = !done;
					number.textContent = done ? '✓' : number.dataset.stepNo;
					if (done) {
						number.setAttribute('aria-hidden', 'true');
					} else {
						number.removeAttribute('aria-hidden');
					}
				});
				moveTo(form.dataset.targetStep);
			});
		});
	}

	function initUnsavedNotice(form) {
		const notice = form.querySelector('[data-unsaved-notice]');
		let submitting = false;

		// 처음 표시된 값과 비교하므로, 바꿨다가 원래 값으로 되돌리면 안내를 숨김
		function isChanged(field) {
			if (field.type === 'checkbox' || field.type === 'radio') {
				return field.checked !== field.defaultChecked;
			}
			if (field.tagName === 'SELECT') {
				const saved = Array.from(field.options).findIndex(function(option) {
					return option.defaultSelected;
				});
				return field.options.length > 0 && field.selectedIndex !== Math.max(saved, 0);
			}
			return field.tagName === 'INPUT' && field.type !== 'hidden' && field.value !== field.defaultValue;
		}
		function isUnsaved() {
			return form.dataset.unsaved === 'Y' || Array.from(form.elements).some(isChanged);
		}
		function update() {
			notice.hidden = !isUnsaved();
		}

		// 서비스 목록의 스위치는 폼 바깥에 있으므로 root에서 확인
		root.addEventListener('input', update);
		root.addEventListener('change', update);
		form.addEventListener('submit', function() {
			submitting = true;
		});
		form.addEventListener('unsaved:failed', function() {
			submitting = false;
		});
		// 뒤로 가기로 돌아오면 브라우저가 이전 입력값을 복원함
		window.addEventListener('pageshow', function() {
			submitting = false;
			update();
		});
		window.addEventListener('beforeunload', function(event) {
			if (!submitting && isUnsaved()) {
				event.preventDefault();
				event.returnValue = '';
			}
		});
		update();
	}

	function initServiceUsage(form) {
		const save = form.querySelector('[type="submit"]');
		const error = document.getElementById('service_error');

		root.querySelectorAll('.sla-service-toggle input').forEach(function(input) {
			const state = input.closest('label').querySelector('[data-state]');
			input.addEventListener('change', function() {
				state.textContent = input.checked ? state.dataset.on : state.dataset.off;
			});
		});

		form.addEventListener('submit', function(event) {
			event.preventDefault();
			save.disabled = true;
			error.hidden = true;
			Rhymix.ajax(null, new FormData(form), function(data) {
				window.location.href = data.redirect_url.replace(/&amp;/g, '&');
			}, function(data) {
				save.disabled = false;
				form.dispatchEvent(new Event('unsaved:failed'));
				error.textContent = getErrorMessage(data, error);
				error.hidden = false;
			});
		});
	}

	/* 애플 키 파일과 같은 폴더에 만든 임시 파일에 실제로 접근해 보고, 차단된 경우가 아니면 경고를 표시 */
	function checkAppleFile(form) {
		const action = 'sociallogin.procSocialloginAdminCheckAppleFile';
		const show = function(result) {
			form.className = result === 'exposed' ? 'sla-alert is-error' : 'sla-notice';
			form.querySelectorAll('[data-result]').forEach(function(element) {
				element.hidden = element.dataset.result !== result;
			});
			form.hidden = result === 'safe';
		};

		Rhymix.ajax(action, {}, function(data) {
			fetch(data.url, { credentials: 'omit', cache: 'no-store' }).then(function(response) {
				return response.text().then(function(text) {
					if (response.ok && text.trim() === data.token) {
						return 'exposed';
					}
					// 일시적인 서버 오류나 요청 제한을 차단된 것으로 판단하지 않음
					return response.status >= 500 || response.status === 429 ? 'unknown' : 'safe';
				});
			}).catch(function() {
				return 'unknown';
			}).then(function(result) {
				show(result);
				Rhymix.ajax(action, { finished_token: data.token }, function() {}, function() {
					return false;
				});
			});
		}, function() {
			show('unknown');
			return false;
		});
	}

	/* Google 클라이언트 JSON 파일을 브라우저에서 읽어 키를 자동으로 입력. 파일은 서버로 전송하지 않음 */
	function initGoogleClientJson(file) {
		const result = document.getElementById('google_client_json_result');

		file.addEventListener('change', function() {
			if (!file.files.length) {
				return;
			}
			result.hidden = true;
			file.files[0].text().then(function(text) {
				// 데스크톱 앱 등 다른 유형의 클라이언트는 web 항목이 없음
				const client = JSON.parse(text).web;
				if (![client.client_id, client.client_secret].every(function(value) { return typeof value === 'string' && value.trim() !== ''; })) {
					throw new Error('invalid client json');
				}
				['client_id', 'client_secret'].forEach(function(name) {
					const input = document.getElementById(name);
					input.value = client[name].trim();
					input.classList.remove('is-invalid');
				});
				return true;
			}).catch(function() {
				return false;
			}).then(function(loaded) {
				result.textContent = loaded ? result.dataset.success : result.dataset.invalid;
				result.classList.toggle('is-error', !loaded);
				result.hidden = false;
			});
		});
	}

	/* 단계별 입력 */
	function initWizard(form, verifyIssuer) {
		const isNew = form.dataset.new === 'Y';
		const steps = Array.from(form.querySelectorAll('[data-step]'));
		const tabs = Array.from(form.querySelectorAll('[data-goto]'));
		const prev = form.querySelector('[data-prev]');
		const next = form.querySelector('[data-next]');
		const save = form.querySelector('[data-save]');
		const error = form.querySelector('[data-error]');
		let current = Number(form.dataset.wizard);
		let reached = current;

		function show(index) {
			current = index;
			reached = Math.max(reached, index);
			steps.forEach(function(step, i) {
				step.hidden = i !== index;
			});
			tabs.forEach(function(tab, i) {
				tab.disabled = isNew && i > reached;
				tab.classList.toggle('is-done', isNew && i < index);
				if (i === index) {
					tab.setAttribute('aria-current', 'step');
				} else {
					tab.removeAttribute('aria-current');
				}
			});
			prev.hidden = index === 0;
			next.hidden = index === steps.length - 1;
			save.hidden = isNew && !next.hidden;
			error.hidden = true;
		}

		function move(index) {
			show(index);
			steps[index].querySelector('.sla-step-title').focus();
		}

		// 숨겨진 단계에는 브라우저의 오류 안내를 표시할 수 없으므로, 해당 단계로 이동한 후 표시
		function validate(index) {
			const invalid = Array.from(steps[index].querySelectorAll('input, select')).find(function(input) {
				return !input.checkValidity();
			});
			if (!invalid) {
				return true;
			}
			show(index);
			const details = invalid.closest('details');
			if (details) {
				details.open = true;
			}
			invalid.classList.add('is-invalid');
			invalid.reportValidity();
			return false;
		}

		function goTo(index) {
			// 앞으로 갈 때만 지나가는 단계의 입력을 확인
			for (let i = current; i < index; i++) {
				if (!validate(i)) {
					return;
				}
				if (verifyIssuer && steps[i].querySelector('#oidc_discover')) {
					const verified = verifyIssuer(function() {
						// 확인하는 동안 다른 단계로 이동했다면 그대로 둠
						if (current === i) {
							goTo(index);
						}
					});
					if (!verified) {
						if (current !== i) {
							move(i);
						}
						return;
					}
				}
			}
			move(index);
		}

		form.addEventListener('input', function(event) {
			event.target.classList.remove('is-invalid');
		});
		tabs.forEach(function(tab, i) {
			tab.addEventListener('click', function() {
				goTo(i);
			});
		});
		prev.addEventListener('click', function() {
			move(current - 1);
		});
		next.addEventListener('click', function() {
			goTo(current + 1);
		});

		// 코어는 저장 버튼을 누르면 3초 동안 비활성화하므로, 입력 오류를 고친 후 바로 다시 저장할 수 있도록 제외 (중복 저장은 아래에서 방지)
		save.addEventListener('click', function(event) {
			event.stopPropagation();
		});

		form.addEventListener('submit', function(event) {
			event.preventDefault();
			// 마지막 단계 전에 Enter 키를 누르면 다음 단계로 이동
			if (save.hidden) {
				goTo(current + 1);
				return;
			}
			if (save.disabled || !steps.every(function(step, i) { return validate(i); })) {
				return;
			}

			save.disabled = true;
			error.hidden = true;
			Rhymix.ajax(null, new FormData(form), function(data) {
				window.location.href = data.redirect_url.replace(/&amp;/g, '&');
			}, function(data) {
				save.disabled = false;
				error.textContent = getErrorMessage(data, error);
				error.hidden = false;
			});
		});
	}

	/* 연결 테스트 */
	function initServiceTest(container) {
		const service = container.dataset.service;

		/* API 키 점검 */
		const item = document.getElementById('key_check');
		const checkButton = item.querySelector('[data-check-key]');
		const message = item.querySelector('[data-message]');
		const detail = item.querySelector('[data-detail]');

		function showCheck(status, text, detailText) {
			item.dataset.status = status;
			message.textContent = text;
			detail.textContent = detailText || '';
			detail.hidden = !detailText;
			checkButton.disabled = status === 'checking';
		}
		function checkKey() {
			showCheck('checking', checkButton.dataset.checking);
			Rhymix.ajax('sociallogin.procSocialloginAdminCheckService', { service: service }, function(data) {
				showCheck(data.status, data.status_message, data.detail);
			}, function(data) {
				showCheck('unknown', getErrorMessage(data, checkButton));
			});
		}
		checkButton.addEventListener('click', checkKey);
		if (container.dataset.check === 'Y') {
			checkKey();
		}

		/* 로그인 테스트. 팝업이 차단되면 현재 창에서 진행 */
		const form = document.getElementById('login_test_form');
		let isResult = container.dataset.tested === 'Y';
		form.addEventListener('submit', function() {
			// 결과가 표시된 창에서 다시 테스트하면 새 창의 결과를 받아야 함
			isResult = false;
			const popup = window.open('', 'sociallogin_test', 'width=600,height=760');
			form.target = popup ? 'sociallogin_test' : '_self';
			if (popup) {
				const waiting = document.getElementById('login_test_waiting');
				waiting.textContent = waiting.dataset.message;
				popup.focus();
			}
		});

		// 서비스에 따라 window.opener를 사용할 수 없으므로 BroadcastChannel로 원래 화면에 알림. 원래 화면이 없으면 팝업에 결과를 그대로 표시
		if (window.BroadcastChannel) {
			const channel = new BroadcastChannel('sociallogin_test');
			channel.addEventListener('message', function(event) {
				if (event.data.service !== service) {
					return;
				}
				if (isResult && event.data.type === 'received') {
					window.close();
				} else if (!isResult && event.data.type === 'finished') {
					channel.postMessage({ type: 'received', service: service });
					window.location.reload();
				}
			});
			if (isResult) {
				channel.postMessage({ type: 'finished', service: service });
				// 새로고침했을 때 완료 알림을 다시 보내지 않도록 주소에서 제거
				const url = new URL(window.location.href);
				url.searchParams.delete('tested');
				window.history.replaceState(null, '', url);
			}
		}

		/* 테스트 후 서비스 켜기 */
		const enableButton = container.querySelector('[data-enable-service]');
		if (enableButton) {
			enableButton.addEventListener('click', function() {
				const error = document.getElementById('test_error');
				enableButton.disabled = true;
				error.hidden = true;
				Rhymix.ajax('sociallogin.procSocialloginAdminToggleService', { service: service, enabled: 'Y' }, function() {
					window.location.href = enableButton.dataset.redirect;
				}, function(data) {
					enableButton.disabled = false;
					error.textContent = getErrorMessage(data, error);
					error.hidden = false;
				});
			});
		}
	}

	/* OpenID Connect. 발급자를 확인하는 함수를 반환 */
	function initOidcForm(form) {
		const button = document.getElementById('oidc_discover');
		const issuer = document.getElementById('oidc_issuer');
		const discoveryUrl = document.getElementById('oidc_discovery_url');
		const result = document.getElementById('oidc_discover_result');
		const endpoints = Array.from(document.querySelectorAll('#oidc_manual_endpoints [data-endpoint]'));
		const addressInputs = [issuer, discoveryUrl].concat(endpoints);
		// 저장된 주소를 바꾸지 않았다면 제공자에 장애가 있어도 다른 설정을 바꿀 수 있도록 확인하지 않음
		const savedAddress = form.dataset.new === 'Y' ? null : getAddress('defaultValue');
		let verifiedAddress = null;
		let onVerified = null;

		function getAddress(property) {
			return JSON.stringify(addressInputs.map(function(input) {
				return input[property];
			}));
		}

		// 제공자 정보 주소를 발급자에 입력했는지 확인 (OidcProvider::_isDiscoveryUrl()과 같은 기준)
		function isDiscoveryUrl(url) {
			return url.includes('/.well-known/') || url.includes('?');
		}

		// 필수 엔드포인트를 모두 직접 지정하면 제공자 정보를 조회하지 않음 (OidcProvider::getMetadata()와 같은 기준)
		function isManual() {
			return discoveryUrl.value === '' && issuer.value !== '' && !isDiscoveryUrl(issuer.value) && endpoints.every(function(input) {
				return input.value !== '' || !['authorization_endpoint', 'token_endpoint', 'jwks_uri'].includes(input.dataset.endpoint);
			});
		}

		function showResult(message, isError) {
			result.textContent = message;
			result.classList.toggle('is-error', isError);
			result.hidden = false;
		}

		// 발급자를 바꾸면 이전 제공자의 Discovery URL이 남지 않도록 비움
		issuer.addEventListener('input', function() {
			discoveryUrl.value = '';
			issuer.required = true;
			result.hidden = true;
		});
		discoveryUrl.addEventListener('input', function() {
			issuer.required = discoveryUrl.value === '';
		});

		function discover() {
			const address = getAddress('value');
			button.disabled = true;
			showResult(result.dataset.checking, false);

			Rhymix.ajax('sociallogin.procSocialloginAdminOidcDiscover', {
				issuer: issuer.value,
				discovery_url: discoveryUrl.value
			}, function(data) {
				button.disabled = false;
				// 확인하는 동안 주소를 바꿨다면 이전 주소의 결과는 사용하지 않음
				if (address !== getAddress('value')) {
					result.hidden = true;
					return;
				}

				// 다음 단계로 이동하는 중이면 입력한 발급자를 다른 값으로 바꾸고 지나가지 않도록 중단
				const callback = onVerified;
				if (callback && issuer.value !== '' && !isDiscoveryUrl(issuer.value) && issuer.value.replace(/\/+$/, '') !== data.metadata.issuer.replace(/\/+$/, '')) {
					showResult(result.dataset.mismatch, true);
					return;
				}

				// 발급자 주소에서 유추할 수 없는 주소로 조회했다면 로그인할 때도 같은 주소를 사용하도록 저장
				const metadata = data.metadata;
				if (data.discovery_url !== metadata.issuer.replace(/\/+$/, '') + '/.well-known/openid-configuration') {
					discoveryUrl.value = data.discovery_url;
				}
				issuer.value = metadata.issuer;
				issuer.classList.remove('is-invalid');

				// 직접 지정한 값으로 저장되지 않도록 조회한 엔드포인트는 안내 문구로만 표시
				endpoints.forEach(function(input) {
					input.placeholder = metadata[input.dataset.endpoint] || '';
				});
				showResult(result.dataset.success, false);
				verifiedAddress = getAddress('value');
				if (callback) {
					callback();
				}
			}, function(data) {
				button.disabled = false;
				if (address !== getAddress('value')) {
					result.hidden = true;
					return;
				}
				showResult(getErrorMessage(data, button), true);
			});
		}
		button.addEventListener('click', function() {
			onVerified = null;
			discover();
		});

		// 공개 클라이언트(none)는 Client Secret을 사용하지 않고 PKCE를 항상 사용
		const method = document.getElementById('oidc_auth_method');
		const secret = document.getElementById('oidc_client_secret');
		const pkce = document.getElementById('use_pkce');
		let usePkce = pkce.checked;
		function updateMethod() {
			const isPublic = method.value === 'none';
			document.getElementById('oidc_secret_field').hidden = isPublic;
			secret.required = !isPublic && secret.dataset.saved === 'N';
			pkce.checked = isPublic || usePkce;
			pkce.disabled = isPublic;
		}
		method.addEventListener('change', updateMethod);
		pkce.addEventListener('change', function() {
			usePkce = pkce.checked;
		});
		updateMethod();

		// 서버의 업로드 용량 제한을 넘은 파일은 코어가 요청에서 제외하여 서버에서 알 수 없으므로 전송하기 전에 확인
		const icon = document.getElementById('oidc_icon_upload');
		icon.addEventListener('change', function() {
			const tooLarge = icon.files.length > 0 && icon.files[0].size > Number(icon.dataset.maxSize);
			icon.setCustomValidity(tooLarge ? icon.dataset.tooLarge : '');
			icon.reportValidity();
		});

		// 선택한 방식의 아이콘 입력란만 표시. URL을 선택하면 골라 둔 파일을 검사하거나 전송하지 않도록 비활성화
		function updateIconType() {
			const type = document.querySelector('input[name="icon_type"]:checked').value;
			document.querySelectorAll('[data-icon-type]').forEach(function(panel) {
				panel.hidden = panel.dataset.iconType !== type;
			});
			icon.disabled = type !== 'upload';
		}
		document.querySelectorAll('input[name="icon_type"]').forEach(function(input) {
			input.addEventListener('change', updateIconType);
		});
		updateIconType();

		/* 버튼 색상 선택 */
		document.querySelectorAll('[data-color-for]').forEach(function(picker) {
			const input = document.getElementById(picker.dataset.colorFor);
			picker.addEventListener('input', function() {
				input.value = picker.value;
				input.classList.remove('is-invalid');
			});
			input.addEventListener('input', function() {
				if (input.checkValidity() && input.value) {
					picker.value = input.value;
				}
			});
		});

		// 확인이 필요 없거나 이미 확인했으면 true를 반환하고, 아니면 확인에 성공한 후 callback을 호출
		return function(callback) {
			if (isManual() || [savedAddress, verifiedAddress].includes(getAddress('value'))) {
				return true;
			}
			onVerified = callback;
			if (!button.disabled) {
				discover();
			}
			return false;
		};
	}
});
