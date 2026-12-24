---
paths:
  - ".github/**"
---

## CI / CD

**검증 게이트 정책: 검증은 로컬에서 끝낸다.** `feature/* → dev` PR에는 CI를 걸지 않고(로컬 pre-push 훅이 실질 게이트), CI는 `dev → main` 배포 PR에서만 돈다. 세부 근거·pre-push 훅 동작·CI 러너 구성은 → @.claude/rules/testing.md (0·5번 섹션)

- **GitHub Actions**(`.github/workflows/ci.yml`)는 **`main` 대상 PR에서만** 실행(`on.pull_request.branches: [main]`) — `dev`로 가는 PR·어떤 브랜치로의 push에도 CI가 돌지 않는다:
  - `quality` 잡(단일) — `composer cs` + `composer analyse` + `composer audit`(의존성 취약점 — 발견되면 실패) + `npm audit`(에디터) → `docker run`으로 MySQL 컨테이너 기동(실행별 전용 네트워크) → `tests` DB 마이그레이션 → worker DB 복제 → `composer test:coverage`(ParaTest 4-worker + 커버리지).
  - 커버리지는 별도 잡으로 두지 않는다 — 잡을 쪼개면 checkout·`composer install`·MySQL 기동이 중복되고 같은 스위트를 두 번 돌리게 된다. `build/coverage.txt`는 잡 서머리에, `build/cobertura.xml`은 PR 고정 코멘트로 게시된다(둘 다 `continue-on-error` — 게시 실패가 게이트를 막지 않는다).
  - PHP는 `shivammathur/setup-php`를 쓰지 않는다 — 첫 스텝이 PHP 8.5 미만이면 PPA로 올리고, 확장·커버리지 드라이버(pcov/xdebug)가 없으면 설치한 뒤 검사해 어긋나면 즉시 실패시킨다.
  - worker DB 복제(`bin/clone-test-dbs.sh`)는 러너 호스트가 아니라 **MySQL 컨테이너 안의 클라이언트**로 돈다(`MYSQL_DOCKER_CONTAINER`). 러너의 `mysqldump`가 MariaDB 판이면 MySQL 전용 옵션을 몰라 옵션 파싱 단계에서 죽는다(`unknown variable 'set-gtid-purged=OFF'`, exit 7).
- **GitHub 호스팅 러너**(`runs-on: ubuntu-latest`)에서 두 잡 모두 돈다 — 공개 저장소라 포크 PR 코드가 조직 self-hosted 러너에서 실행되지 않게 하기 위해서다. 배포(`deploy.yml`)도 GitHub 호스팅 러너에서 돈다(아래 배포 절).
- 이 저장소는 표준 CI4 스켈레톤(`app/Config/App.php`·`Constants.php`·`system/`·`public/index.php`·`spark`)을 **gitignore** 하고 커스텀 Config만 추적한다. CI는 `vendor/codeigniter4/framework`에서 누락 스켈레톤을 복원(없는 항목만 복사 + `system` 심링크)한 뒤 검사를 돌린다. 로컬도 동일 방식으로 복원 가능.
- 권장: GitHub 브랜치 보호 규칙으로 `main`·`dev` 직접 push 차단 + `main` 대상 PR은 CI 통과를 머지 조건으로 설정(`dev` 대상 PR은 CI가 없으므로 코드 리뷰 승인만 조건으로).

### 배포 (CD) — `.github/workflows/deploy.yml`

- 트리거: `main`에 머지(push)되면 즉시 SSH로 운영 서버에 배포된다. `workflow_dispatch`로 수동 재배포도 가능(`main`에서만 — 다른 브랜치에서 실행하면 배포 잡이 건너뛰어진다).
- 접속 경로: GitHub 호스팅 러너가 **Tailscale 임시 노드**(`tag:aicopia-deploy`)로 tailnet에 붙어 서버에 SSH 접속하고, 잡이 끝나면 노드가 제거된다. 인증은 GitHub OIDC(workload identity federation)라 Tailscale 장기 키를 저장하지 않는다. 공개 저장소이므로 배포를 self-hosted 러너로 되돌리지 않는다.
  - `production` 환경(Environments)은 만들어져 있지만 **Required reviewers 승인 게이트는 설정돼 있지 않다**(2026-07-30 확인, `protection_rules: []`) — `dev → main` PR을 머지하는 순간 사람의 추가 승인 없이 바로 배포되므로, 머지 자체를 신중히 판단할 것. 승인 게이트가 필요해지면 GitHub Settings → Environments → `production` → Required reviewers에서 지정한다.
- 서버 배포 순서: `git reset --hard origin/main` → `composer install --no-dev` → **스켈레톤 복원(없는 항목만 복사)** → `php spark cache:clear`.
  - `.env`와 gitignore된 스켈레톤은 untracked라 `git reset --hard`에도 보존된다.
  - gitignore된 표준 CI4 스켈레톤(`app/Config` 표준 파일·`system`·`spark`·`public/index.php`)은 `composer install` 직후 vendor 프레임워크에서 복원한다(없는 항목만 복사 + `[ -e ]` 가드라 커스텀 Config·`.env`는 덮어쓰지 않음). 신규 서버·프레임워크 업데이트로 Config가 추가돼도 자동으로 채워진다.
- **DB 마이그레이션은 수동**: 일반 배포에서는 실행하지 않는다. 마이그레이션이 필요하면 Actions 탭에서 `workflow_dispatch`로 **`run_migration = true`**를 선택해 배포를 실행하면 그때만 `php spark migrate --all`이 돈다. (서버에 직접 SSH로 `php spark migrate`를 돌려도 됨.)
- **필수 GitHub Secrets**: `SSH_TAILNET_HOST`(서버의 Tailscale IP), `SSH_HOST_FINGERPRINT`(서버 호스트 키 지문), `TS_OAUTH_CLIENT_ID`·`TS_AUDIENCE`(Tailscale federated identity), `SSH_USER`, `SSH_PRIVATE_KEY`(개인키), `DEPLOY_PATH`(서버의 git 클론 경로). 앞의 4개 중 하나라도 없으면 배포가 접속 전에 실패한다. 예전 `SSH_HOST`·`SSH_PORT`는 더 이상 쓰지 않는다(포트는 `deploy.yml`에 22로 고정). 선택: Variable `PRODUCTION_URL`.
- **사전 준비(1회)**: ① 운영 서버에 이 저장소를 git clone하고 `.env`·스켈레톤·`writable/` 권한을 세팅, ② GitHub Settings → Environments에서 `production` 환경 생성(현재 승인 게이트 없이 사용 중 — 필요 시 Required reviewers 추가), ③ 배포용 SSH 키를 서버 `authorized_keys`에 등록하고 개인키를 `SSH_PRIVATE_KEY` Secret에 저장, ④ 아래 Tailscale 설정.
- **Tailscale 설정(1회)**:
  - 정책 파일의 `tagOwners`에 `tag:aicopia-deploy`를 추가하고, 이 태그에는 **운영 서버의 SSH 포트(tcp)만** 허용한다. 모든 출발지(`*`)를 허용하는 기본 규칙이 남아 있으면 이 태그도 tailnet 전체에 접근하므로 함께 좁힌다.
  - Trust credentials에서 GitHub용 federated identity를 만든다: scope는 `auth_keys` 쓰기, 태그는 `tag:aicopia-deploy`, subject는 `repo:aivance-kr@308968254/AICopia@1283614203:environment:production`(이 저장소는 숫자 ID가 붙는 immutable subject를 쓴다). 발급된 client ID와 audience를 Secret에 저장한다.
  - GitHub Settings → Environments → `production` → Deployment branches를 `main`으로 제한한다. subject에 브랜치가 들어가지 않으므로, 이 제한이 없으면 다른 브랜치의 워크플로우도 같은 자격을 얻는다.
  - 호스트 키 지문은 서버에서 아래 명령으로 얻는다. ssh-action이 ECDSA 키를 먼저 협상하므로 ED25519가 아니라 ECDSA 지문을 쓴다.
    ```bash
    ssh-keygen -lf /etc/ssh/ssh_host_ecdsa_key.pub | awk '{print $2}'
    ```
- 마이그레이션은 되돌리기 어렵다 — `run_migration` 실행 전 `deploy.yml`의 mysqldump 백업 단계(주석) 활성화를 권장.
