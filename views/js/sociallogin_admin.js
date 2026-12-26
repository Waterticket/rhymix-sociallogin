/* 데이터 삭제 */
function deleteDate(date_srl)
{
	get_by_id('date_srl').value = date_srl;
    var dF = get_by_id('deleteForm');
	dF.submit();
}

/* OpenID Connect 제공자 정보 불러오기 */
document.addEventListener('DOMContentLoaded', function() {
	const button = document.getElementById('oidc_discover');
	if (!button) {
		return;
	}

	const issuer = document.getElementById('oidc_issuer');
	const discoveryUrl = document.getElementById('oidc_discovery_url');
	const result = document.getElementById('oidc_discover_result');

	// 발급자를 바꾸면 이전 제공자의 Discovery URL이 남지 않도록 비움
	issuer.addEventListener('input', function() {
		discoveryUrl.value = '';
	});

	// 서버의 업로드 용량 제한을 넘은 파일은 코어가 요청에서 제외하여 서버에서 알 수 없으므로 전송하기 전에 확인
	const icon = document.getElementById('oidc_icon_upload');
	icon.addEventListener('change', function() {
		const tooLarge = icon.files.length > 0 && icon.files[0].size > Number(icon.getAttribute('data-max-size'));
		icon.setCustomValidity(tooLarge ? icon.getAttribute('data-too-large') : '');
		icon.reportValidity();
	});

	button.addEventListener('click', function() {
		button.disabled = true;
		result.hidden = true;

		window.exec_json('sociallogin.procSocialloginAdminOidcDiscover', {
			issuer: issuer.value,
			discovery_url: discoveryUrl.value
		}, function(data) {
			button.disabled = false;

			// 발급자 주소에서 유추할 수 없는 주소로 조회했다면 로그인할 때도 같은 주소를 사용하도록 저장
			const metadata = data.metadata;
			if (data.discovery_url !== metadata.issuer.replace(/\/+$/, '') + '/.well-known/openid-configuration') {
				discoveryUrl.value = data.discovery_url;
			}
			issuer.value = metadata.issuer;

			// 직접 지정한 값으로 저장되지 않도록 조회한 엔드포인트는 안내 문구로만 표시
			document.querySelectorAll('#oidc_manual_endpoints [data-endpoint]').forEach(function(input) {
				input.placeholder = metadata[input.getAttribute('data-endpoint')] || '';
			});
			document.getElementById('oidc_manual_endpoints').open = true;
			result.hidden = false;
		}, function(data) {
			button.disabled = false;
			if (!data || !data.message) {
				window.alert(button.getAttribute('data-failed'));
				return false;
			}
		});
	});
});
