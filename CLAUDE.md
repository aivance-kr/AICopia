# CLAUDE.md

이 파일은 이 저장소에서 작업할 때 Claude Code(claude.ai/code)에 제공되는 가이드입니다.

## 저장소 개요

**AICopia**는 단일 CodeIgniter 4 기반 쇼핑몰 솔루션입니다. 저장소 루트가 곧 하나의 CI4 프로젝트이며(`app/`, `public/`가 루트 바로 아래), 기업형 사이트(페이지·게시판·문의)와 풀 쇼핑몰(상품·장바구니·주문·PG 결제)을 AI 운영 보조 레이어(AI 카테고리 추천, 리뷰 요약, 문의 자동분류/Triage, 시맨틱 검색, 재입고 제안 등) 위에 함께 제공합니다.

모든 `php spark` / `composer` / `git` 명령은 **저장소 루트에서** 실행합니다. `default/`, `shop/` 같은 하위 프로젝트는 없습니다.

## 언어 규칙

- 모든 응답·설명은 한국어로 작성합니다.
- 코드 주석도 한국어로 작성합니다.
- 커밋 메시지는 한국어 + 변경 내용에 맞는 이모지 접두사(아래 Git 워크플로우 참고).

## 명령어

```bash
php spark serve --host 127.0.0.1 --port 8303  # 개발 서버 실행 (copia.test, Caddy 리버스 프록시 경유)
php spark migrate            # 대기 중인 마이그레이션 전체 실행 (테이블 생성 + 시드)
php spark migrate:rollback   # 마지막 마이그레이션 배치 롤백
php spark db:seed <Seeder>   # 시더 실행 (예: ProductSeeder, PostSeeder)
```

> ⚠️ **`--host` 를 빼면 `copia.test` 접속이 `502 Bad Gateway` 로 실패한다.** 기본값 `localhost` 는 이 macOS 환경에서 IPv6(`::1`)로만 리슨되는데, `copia.test` 를 프록시하는 공용 Caddy(`~/claude-works/dev-proxy/Caddyfile`)는 `127.0.0.1:8303`(IPv4)로 연결을 시도해 거부당한다. 반드시 `--host 127.0.0.1` 을 명시할 것.

```bash
composer test                # PHPUnit
composer analyse             # PHPStan (레벨 6)
composer cs                  # 코드 스타일 검사 (PHP-CS-Fixer, dry-run)
composer cs-fix              # 코드 스타일 자동 수정
composer rector              # 리팩토링 미리보기 (dry-run)
composer rector-fix          # 리팩토링 적용
composer check               # cs + analyse + test 일괄
```

### 스케줄 / 배치 명령 (`app/Commands/`)

| 명령 | 클래스 | 용도 |
|------|--------|------|
| `php spark orders:expire [분]` | `ExpireOrders` | N분(기본 30분) 초과한 `pending` 주문 만료 처리 |
| `php spark grades:upgrade` | `UpgradeGrades` | 회원 등급 재계산 |
| `php spark coupons:birthday` | `IssueBirthdayCoupons` | 생일 쿠폰 발급 |
| `php spark stats:purge-logs` | `PurgeAccessLogs` | 오래된 접속 로그 정리 |
| `php spark ai:work` | `WorkAiJobs` | 대기 중인 AI 작업 처리 (`ai_jobs` 테이블) |
| `php spark users:purge-withdrawn [일수]` | `PurgeWithdrawnUsers` | 보관 기간 경과 탈퇴회원 개인정보 파기 |
| `php spark settings:encrypt` | `EncryptSettings` | 평문으로 저장된 API 키·비밀번호 암호화 (1회성, `encryption.key` 필요) |

**크론 (운영 환경 — 단 1줄 등록):**
```
* * * * * cd /path/to/AICopia && php spark tasks:run >> /dev/null 2>&1
```
`Config/Tasks.php`가 `settings` 테이블에서 활성화된 잡을 읽어 스케줄러에 등록합니다. 잡→명령 매핑(`schedule_orders_expire`, `schedule_grades_upgrade`, `schedule_coupons_birthday`, `schedule_stats_purge_logs`, `schedule_ai_work`, `schedule_users_purge_withdrawn`)은 **`/admin/schedule`**에서 관리합니다(활성화·주기 설정).

## 초기 설정

```bash
composer install
# 표준 CI4 스켈레톤은 gitignore 되어 있어 vendor에서 복원한다(없는 항목만 복사 → 커스텀 Config 보존).
for src in vendor/codeigniter4/framework/app/Config/*; do
  dest="app/Config/$(basename "$src")"; [ -e "$dest" ] || cp -r "$src" "$dest"
done
[ -e system ] || ln -s vendor/codeigniter4/framework/system system
cp vendor/codeigniter4/framework/env .env   # 이후 편집: DB, CI_ENVIRONMENT, AI 키, PG 키, OAuth 키, SMTP
# .env 에서 database.default.DBDriver / database.tests.DBDriver 줄은 삭제한다.
#   (그 줄이 있으면 Registrar 의 타임존 인식 드라이버가 무시된다 — 아래 "타임존 규약" 참고)
# $appTimezone 은 Config/Registrar.php 에서 Asia/Seoul 로 고정되므로 App.php 는 손대지 않는다.
php spark key:generate         # .env 에 encryption.key 생성 (API 키 암호화) — 이미 있으면 다시 만들지 않는다
php spark migrate              # 테이블 생성 + 기본 데이터 시드
```

기본 관리자 계정은 없다. `php spark admin:create <이메일>` 로 만들며, 임시 비밀번호는 그 출력에 1회만 표시되고 최초 로그인 시 변경이 강제된다(`must_change_password` + `ForcePasswordChangeFilter`). 접근을 잃으면 같은 명령에 `--reset` 을 붙인다. 마이그레이션·시더에 관리자나 고정 비밀번호를 다시 넣지 않는다.

리눅스 업로드 권한: `chmod -R 755 public/uploads writable`

## Git 워크플로우

브랜치 모델·표준 흐름·규칙은 규칙 문서로 분리했습니다 → @.claude/rules/git-workflow.md

## 아키텍처

상세는 `.claude/rules/architecture.md` — `app/`·`tests/` 작업 시 자동 로드된다.

## 코딩 표준 & 보안

세부 지침은 규칙 문서로 분리했습니다:

- **코딩 표준·네이밍·레이어 책임·안티패턴·권장 스타일·도메인 예외·성능/쿼리** → @.claude/rules/code-style.md
- **보안(입력 검증·XSS·CSRF·시크릿·업로드)** → @.claude/rules/security.md

## 엑셀 (PhpSpreadsheet)

엑셀 내보내기·읽기는 의존성으로 포함된 **PhpSpreadsheet**(`phpoffice/phpspreadsheet`)를 사용합니다.

```php
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// 내보내기
$spreadsheet = new Spreadsheet();
// 사용자 입력이 '=' 로 시작해도 수식이 되지 않게 한다
$spreadsheet->setValueBinder(new \PhpOffice\PhpSpreadsheet\Cell\StringValueBinder()->setNumericConversion(false));
$sheet = $spreadsheet->getActiveSheet();
$sheet->fromArray($rows, null, 'A1');

$response = service('response');
$response->setHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
$response->setHeader('Content-Disposition', 'attachment; filename="export.xlsx"');
ob_start();
(new Xlsx($spreadsheet))->save('php://output');
return $response->setBody(ob_get_clean());

// 읽기
$spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($filePath);
$rows = $spreadsheet->getActiveSheet()->toArray();
```

- 대용량(1만 행 이상)은 청크 단위 처리(`ChunkReadFilter`) 적용.
- 업로드 파일은 `public/` 외부(`writable/uploads/`)에 저장 후 처리하고, 완료 즉시 임시 파일 삭제.

## 개발 품질 게이트 (필수)

커밋·PR 전 통과 기준(cs · analyse · rector · test)과 테스트 DB 설정은 규칙 문서로 분리했습니다 → @.claude/rules/testing.md

## CI / CD

상세는 `.claude/rules/ci-cd.md` — `.github/` 작업 시 자동 로드된다. 검증은 로컬에서 끝내고 CI는 dev→main 배포 PR에서만 돈다.
