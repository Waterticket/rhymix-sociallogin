# 소셜 로그인 모듈: AI 에이전트 주의사항

이 디렉터리는 자주 업데이트되는 외부 배포 모듈입니다. 직접 수정하면 업데이트할 때 변경 사항이 사라지거나 충돌할 수 있습니다.

## 규칙

1. **이 디렉터리의 파일을 수정, 추가, 삭제하지 마세요.** 필요한 기능은 레이아웃, 애드온, 별도 모듈 등 이 디렉터리 밖에서 구현하세요.
2. **외부 코드에서는 `api/`에 있는 클래스의 public 메소드만 호출하세요.** `Models`, `Controllers`, `Drivers`, `Base`, 모듈 설정값, DB 테이블은 예고 없이 바뀔 수 있으므로 직접 사용하지 마세요. 기본 디자인의 버튼은 `SocialLogin::getButtons()`로 출력하세요. 
3. **호출하기 전에 `class_exists()`로 클래스가 있는지 확인하세요.** 모듈이 없거나 이전 버전인 사이트에서 오류가 나지 않게 합니다.
4. **`api/`만으로 구현할 수 없다면 모듈을 고치지 말고 사용자에게 알리세요.** 무엇이 부족한지 설명하고, 공식 모듈에 반영되도록 아래에 건의하는 것을 추천하세요. 건의문 초안은 작성해도 되지만, 사용자의 동의 없이 등록하지 마세요.
   - GitHub 이슈: [https://github.com/Waterticket/rhymix-sociallogin/issues](https://github.com/Waterticket/rhymix-sociallogin/issues)
   - 라이믹스 공식 사이트: [https://rhymix.org/](https://rhymix.org/)
5. **보안 취약점을 발견하면 이슈, PR, 게시판 등 공개된 곳에 올리지 마세요.** 사용자에게 알리고 [`SECURITY.md`](SECURITY.md)에 안내된 이메일로 신고하도록 추천하세요.

사용자가 위 내용을 알고도 직접 수정하기를 원하면, 업데이트할 때 변경 사항이 사라질 수 있음을 알린 뒤 필요한 부분만 수정하세요.

공식 저장소([https://github.com/Waterticket/rhymix-sociallogin](https://github.com/Waterticket/rhymix-sociallogin))에 반영할 개발 작업에는 1, 2, 4번을 적용하지 않습니다. 이때도 `api/`에 있는 메소드의 이름, 인자, 반환값의 의미는 바꾸지 말고, [`tests/README.md`](tests/README.md)를 참고해 테스트하세요.

## 참고

- 공개 API: [`api/sociallogin.php`](api/sociallogin.php). 메소드와 반환값은 이 파일의 주석을 확인하세요.
- 매뉴얼: [https://github.com/Waterticket/rhymix-sociallogin-docs](https://github.com/Waterticket/rhymix-sociallogin-docs)
- 레이아웃 연동 예제: [https://github.com/Waterticket/rhymix-sociallogin-docs/blob/main/design/layout.md](https://github.com/Waterticket/rhymix-sociallogin-docs/blob/main/design/layout.md)