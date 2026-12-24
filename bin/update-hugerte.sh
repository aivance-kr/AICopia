#!/usr/bin/env bash
# HugeRTE(위지윅 에디터)에서 실제로 쓰는 파일만 public/hugerte/ 로 복사한다.
#
# 운영 서버에 Node.js 가 없어도 배포(git)만으로 반영되도록 결과물을 커밋한다.
# 버전을 올릴 때: package.json 의 hugerte 버전 수정 → npm install → 이 스크립트 실행 → 커밋.
# 플러그인을 추가하면 아래 PLUGINS 에도 넣는다. langs/ko_KR.js 는 직접 작성한 파일이라 건드리지 않는다.
set -euo pipefail
cd "$(dirname "$0")/.."

SRC=node_modules/hugerte
DEST=public/hugerte
PLUGINS=(lists link image table code)

[ -f "$SRC/package.json" ] || { echo "node_modules/hugerte 가 없습니다. 먼저 npm install 을 실행하세요." >&2; exit 1; }

FILES=(
  license.txt
  hugerte.min.js
  themes/silver/theme.min.js
  models/dom/model.min.js
  icons/default/icons.min.js
  skins/ui/oxide/skin.min.css
  skins/ui/oxide/content.min.css
  skins/content/default/content.min.css
)
for plugin in "${PLUGINS[@]}"; do FILES+=("plugins/$plugin/plugin.min.js"); done

# 빠진 파일이 있으면 기존 것을 지우기 전에 멈춘다.
for file in "${FILES[@]}"; do
  [ -f "$SRC/$file" ] || { echo "패키지에 파일이 없습니다: $file" >&2; exit 1; }
done

rm -rf "${DEST:?}"/{hugerte.min.js,license.txt,themes,models,icons,skins,plugins}
for file in "${FILES[@]}"; do
  mkdir -p "$DEST/$(dirname "$file")"
  cp "$SRC/$file" "$DEST/$file"
done

echo "완료: $(head -2 "$DEST/hugerte.min.js" | tail -1 | tr -d '*')"
