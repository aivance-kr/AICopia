/**
 * 인라인 이벤트 핸들러(onclick="..." 등) 대신 쓰는 이벤트 위임 스크립트.
 *
 * CSP에서 'unsafe-inline'을 빼면 on* 속성은 nonce로도 허용할 수 없다.
 * 그래서 마크업에는 data-* 속성만 두고 실제 동작은 여기서 연결한다.
 *
 *   data-confirm-native="메시지"   폼 제출 / 버튼·링크 클릭 전 브라우저 기본 확인창
 *                                  (쇼핑몰 main.js의 data-confirm 모달과는 별개. 테마가 main.js를
 *                                  바꿔도 삭제 확인이 빠지지 않도록 따로 둔다)
 *   data-action="이름"             클릭 시 실행
 *   data-action-change="이름"      change 시 실행
 *   data-action-input="이름"       input 시 실행
 *   data-fallback-src="주소"        이미지 로드 실패 시 대체 이미지
 *   data-args="[1, 2]"             함수 앞쪽 인자(JSON 배열)
 *
 * 동작은 registerActions({ 이름: 함수 })로 등록한 것만 실행한다.
 * 전역 함수를 이름으로 찾아 부르지 않는다 — 주입된 마크업이 임의 함수를 부르는 통로가 된다.
 * 함수는 (...data-args, 요소, 이벤트) 순서로 인자를 받는다.
 */
(function () {
    'use strict';

    if (window.registerActions) {
        return; // 레이아웃과 뷰에서 중복 로드돼도 리스너는 한 번만 건다
    }

    var actions = new Map();

    window.registerActions = function (map) {
        Object.keys(map).forEach(function (name) {
            actions.set(name, map[name]);
        });
    };

    function run(event, attribute) {
        if (!(event.target instanceof Element)) {
            return;
        }
        var el = event.target.closest('[' + attribute + ']');
        if (!el || el.disabled) {
            return;
        }
        var action = actions.get(el.getAttribute(attribute));
        if (!action) {
            console.error('등록되지 않은 동작: ' + el.getAttribute(attribute));
            return;
        }
        var args = el.dataset.args ? JSON.parse(el.dataset.args) : [];
        action.apply(null, args.concat([el, event]));
    }

    // 확인창은 캡처 단계에서 띄운다 — 다른 리스너보다 먼저 취소 여부가 정해져야 한다.
    document.addEventListener('submit', function (event) {
        var message = event.target.getAttribute('data-confirm-native');
        if (message !== null && !window.confirm(message)) {
            event.preventDefault();
        }
    }, true);

    document.addEventListener('click', function (event) {
        var el = event.target instanceof Element
            ? event.target.closest('button[data-confirm-native], a[data-confirm-native], input[data-confirm-native]')
            : null;
        if (el && !window.confirm(el.getAttribute('data-confirm-native'))) {
            event.preventDefault();
        }
    }, true);

    document.addEventListener('click', function (event) { run(event, 'data-action'); });
    document.addEventListener('change', function (event) { run(event, 'data-action-change'); });
    document.addEventListener('input', function (event) { run(event, 'data-action-input'); });

    // error 이벤트는 버블링되지 않아 캡처 단계에서 받는다.
    document.addEventListener('error', function (event) {
        var img = event.target;
        if (img instanceof HTMLImageElement && img.dataset.fallbackSrc) {
            var fallback = img.dataset.fallbackSrc;
            delete img.dataset.fallbackSrc; // 대체 이미지도 실패하면 무한 반복되므로 한 번만
            img.src = fallback;
        }
    }, true);

    registerActions({
        print: function () { window.print(); },
        selectText: function (el) { el.select(); },
    });
}());
