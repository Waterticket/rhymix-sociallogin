# 라이믹스 소셜 로그인

![라이믹스 소셜 로그인 모듈](views/img/banner.png)

라이믹스에서 SNS 계정으로 로그인하고, 기존 회원 계정에 SNS를 연결할 수 있게 하는 모듈입니다. Google, Naver, Kakao, X, Apple, OpenID Connect를 지원합니다.

## 매뉴얼

API 키 발급, 모듈 설정, 레이아웃에 로그인 버튼을 넣는 방법은 매뉴얼을 참고하세요.

**https://github.com/Waterticket/rhymix-sociallogin-docs**

## 모듈을 직접 수정하지 마세요

이 모듈은 자주 업데이트됩니다. 파일을 직접 수정하면 업데이트할 때 수정한 내용이 사라지거나 충돌할 수 있으므로 권장하지 않습니다.

레이아웃이나 다른 모듈에서 연동할 때는 [`api/`](api/)에 있는 클래스의 메소드만 사용하세요. 그 밖의 클래스와 설정값은 예고 없이 바뀔 수 있습니다.

| `Rhymix\Modules\Sociallogin\Api\SocialLogin` | 반환값 |
| --- | --- |
| `isEnabled()` | 소셜 로그인을 화면에 표시해도 되는지 여부 |
| `isServiceEnabled('kakao')` | 해당 서비스의 버튼을 표시해도 되는지 여부 |
| `getLoginUrl('kakao')` | 로그인을 시작하는 주소 |
| `getServices()` | 버튼을 표시할 서비스 목록 |
| `getLastLoginService()` | 이 브라우저에서 마지막으로 로그인한 서비스. 없으면 빈 문자열 |
| `getButtons()` | 모듈 스킨으로 만든 기본 버튼의 HTML |

사용 예제는 [레이아웃에 소셜 로그인 넣기](https://github.com/Waterticket/rhymix-sociallogin-docs/blob/main/design/layout.md)에 있습니다.

## 기능 추가와 수정 건의

필요한 기능이 없거나 고쳐야 할 점이 있다면 아래로 알려 주세요. 공식 모듈에 반영되면 업데이트한 뒤에도 계속 사용할 수 있습니다.

- [GitHub 이슈](https://github.com/Waterticket/rhymix-sociallogin/issues)
- [라이믹스 공식 사이트](https://rhymix.org/)

## 보안 취약점 신고 (Security)

보안 취약점은 공개된 곳에 올리지 말고 [SECURITY.md](SECURITY.md)에 안내된 이메일로 알려 주세요.

Please do not report security vulnerabilities publicly. See [SECURITY.md](SECURITY.md) for how to report them by email.
