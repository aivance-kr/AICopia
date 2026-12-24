<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>

<div class="container py-4">

    <!-- 헤더 -->
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
        <h4 class="mb-0 fw-bold">쇼핑</h4>
        <form method="get" action="/shop" class="d-flex gap-2">
            <input type="text" name="keyword" class="form-control form-control-sm" style="width:200px"
                   placeholder="상품명 검색" value="<?= esc($keyword ?? '') ?>">
            <?php if ($curCat): ?>
            <input type="hidden" name="category_id" value="<?= $curCat ?>">
            <?php endif; ?>
            <button type="submit" class="btn btn-sm btn-outline-secondary" aria-label="검색"><i class="bi bi-search"></i></button>
        </form>
    </div>

    <?php if (! empty($expandedTerms ?? []) && ! empty($keyword)): ?>
    <div class="alert alert-light border d-flex align-items-center flex-wrap gap-1 py-2 mb-3">
        <i class="bi bi-stars text-primary me-1"></i>
        <span class="small text-muted me-1">AI 연관 검색:</span>
        <?php foreach ($expandedTerms as $term): ?>
        <a href="/shop?keyword=<?= urlencode($term) ?>" class="badge bg-primary-subtle text-primary text-decoration-none border border-primary-subtle"><?= esc($term) ?></a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?= view('shop/components/recommend', ['recommended' => $recommended ?? []]) ?>

    <div class="row g-4">

        <!-- 필터 사이드바 (모바일: 오프캔버스 서랍 / md+: 인라인 사이드바) -->
        <div class="col-lg-2 col-md-3">
            <div class="offcanvas-md offcanvas-start" tabindex="-1" id="filterOffcanvas" aria-labelledby="filterOffcanvasLabel">
                <div class="offcanvas-header d-md-none">
                    <h5 class="offcanvas-title" id="filterOffcanvasLabel">필터 · 카테고리</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#filterOffcanvas" aria-label="닫기"></button>
                </div>
                <div class="offcanvas-body flex-column">
            <!-- 카테고리 -->
            <div class="list-group list-group-flush mb-3">
                <a href="/shop" class="list-group-item list-group-item-action <?= ! $curCat ? 'active' : '' ?> py-2">
                    전체
                </a>
                <?php foreach ($tree as $parent): ?>
                <a href="/shop?category_id=<?= $parent['id'] ?>"
                   class="list-group-item list-group-item-action py-2 fw-semibold <?= $curCat == $parent['id'] ? 'active' : '' ?>">
                    <?= esc($parent['name']) ?>
                </a>
                <?php foreach ($parent['children'] as $child): ?>
                <a href="/shop?category_id=<?= $child['id'] ?>"
                   class="list-group-item list-group-item-action py-1 ps-4 small <?= $curCat == $child['id'] ? 'active' : '' ?>">
                    — <?= esc($child['name']) ?>
                </a>
                <?php endforeach; ?>
                <?php endforeach; ?>
            </div>

            <!-- 가격·할인 필터 -->
            <?php
            $filterBase = array_filter([
                'keyword'     => $keyword ?? '',
                'category_id' => $curCat ?: '',
                'sort'        => $curSort ?? '',
            ], fn($v) => $v !== '');
            ?>
            <form method="get" action="/shop" id="filterForm">
                <?php foreach ($filterBase as $k => $v): ?>
                <input type="hidden" name="<?= esc($k) ?>" value="<?= esc($v) ?>">
                <?php endforeach; ?>
                <div class="border rounded p-3 bg-white small">
                    <div class="fw-semibold mb-2">가격 범위</div>
                    <div class="d-flex align-items-center gap-1 mb-2">
                        <input type="number" name="price_min" id="priceMin" class="form-control form-control-sm"
                               placeholder="최소" min="0" step="1000"
                               value="<?= esc($priceMin ?? '') ?>" style="width:0;flex:1">
                        <span class="text-muted">~</span>
                        <input type="number" name="price_max" id="priceMax" class="form-control form-control-sm"
                               placeholder="최대" min="0" step="1000"
                               value="<?= esc($priceMax ?? '') ?>" style="width:0;flex:1">
                    </div>
                    <div id="priceHint" class="text-danger mb-2 d-none">최소 금액이 최대 금액보다 큽니다.</div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="only_discount" value="1"
                               id="chkDiscount" <?= ($onlyDiscount ?? false) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="chkDiscount">할인 상품만</label>
                    </div>
                    <div class="d-grid gap-1">
                        <button type="submit" class="btn btn-sm btn-dark">필터 적용</button>
                        <a href="/shop<?= $curCat ? '?category_id='.$curCat : '' ?>" class="btn btn-sm btn-outline-secondary">초기화</a>
                    </div>
                </div>
            </form>
                </div><!-- /offcanvas-body -->
            </div><!-- /offcanvas (md+ 인라인) -->
        </div>

        <!-- 상품 목록 -->
        <div class="col-lg-10 col-md-9">

            <!-- 모바일 전용: 필터·카테고리 서랍 열기 (필터 적용 상태 표시) -->
            <?php $filtersActive = $curCat || ($keyword ?? '') !== '' || ($priceMin ?? '') !== '' || ($priceMax ?? '') !== '' || ($onlyDiscount ?? false); ?>
            <button class="btn btn-outline-secondary w-100 d-md-none mb-3" type="button"
                    data-bs-toggle="offcanvas" data-bs-target="#filterOffcanvas" aria-controls="filterOffcanvas">
                <i class="bi <?= $filtersActive ? 'bi-funnel-fill' : 'bi-funnel' ?>"></i> 필터 · 카테고리
                <?php if ($filtersActive): ?><span class="badge bg-dark ms-1">적용됨</span><?php endif; ?>
            </button>

            <!-- 카테고리 소개 카피 (랜딩) -->
            <?php if (! empty($catLanding['description'])): ?>
            <div class="mb-4">
                <h1 class="h4 fw-bold mb-2"><?= esc($catLanding['name']) ?></h1>
                <p class="text-muted mb-0" style="white-space:pre-line"><?= esc($catLanding['description']) ?></p>
            </div>
            <?php endif; ?>

            <!-- 정렬 -->
            <div class="d-flex justify-content-between align-items-center mb-3">
                <span class="text-muted small">총 <?= number_format($total) ?>개 상품</span>
                <div class="d-flex gap-1">
                    <?php
                    $sorts = ['latest' => '최신순', 'price_asc' => '가격 낮은순', 'price_desc' => '가격 높은순'];
                    $safeGet = array_intersect_key($_GET, array_flip(['keyword', 'category_id', 'price_min', 'price_max', 'only_discount']));
                    foreach ($sorts as $sortVal => $sortLabel):
                        $qs = http_build_query(array_merge($safeGet, ['sort' => $sortVal, 'page' => 1]));
                    ?>
                    <a href="/shop?<?= $qs ?>"
                       class="btn btn-sm <?= $curSort === $sortVal ? 'btn-dark' : 'btn-outline-secondary' ?>">
                        <?= $sortLabel ?>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php if (empty($items)):
                // 빈 상태 유형 판별 — 필터/검색으로 0건인지, 카탈로그가 비었는지
                $hasFilter = ($keyword ?? '') !== '' || ($priceMin ?? '') !== '' || ($priceMax ?? '') !== '' || ($onlyDiscount ?? false) || $curCat;
            ?>
            <div class="text-center text-muted py-5">
                <i class="bi bi-bag-x fs-1 d-block mb-2"></i>
                <p class="mb-3"><?= ($keyword ?? '') !== ''
                    ? '‘' . esc($keyword) . '’ 검색 결과가 없습니다.'
                    : ($hasFilter ? '조건에 맞는 상품이 없습니다.' : '등록된 상품이 없습니다.') ?></p>

                <!-- 검색 0건일 때 AI 연관검색어를 여기서 대안으로 제시 -->
                <?php if (! empty($expandedTerms ?? []) && ($keyword ?? '') !== ''): ?>
                <div class="mb-3">
                    <div class="small mb-2"><i class="bi bi-stars text-primary me-1"></i>이런 검색은 어때요?</div>
                    <div class="d-flex flex-wrap justify-content-center gap-1">
                        <?php foreach ($expandedTerms as $term): ?>
                        <a href="/shop?keyword=<?= urlencode($term) ?>" class="badge bg-primary-subtle text-primary text-decoration-none border border-primary-subtle"><?= esc($term) ?></a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- 복구 CTA -->
                <?php if ($hasFilter): ?>
                <div class="d-flex flex-wrap justify-content-center gap-2">
                    <a href="/shop<?= $curCat ? '?category_id=' . $curCat : '' ?>" class="btn btn-sm btn-dark">필터·검색 초기화</a>
                    <?php if ($curCat): ?>
                    <a href="/shop" class="btn btn-sm btn-outline-secondary">전체 상품 보기</a>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php else: ?>

            <!-- 상품 그리드 -->
            <div class="row row-cols-2 row-cols-sm-3 row-cols-lg-4 g-3">
                <?php foreach ($items as $p): ?>
                <?= view('shop/components/product_card', [
                    'p'             => $p,
                    'card_category' => true,
                    'card_badgePos' => 'left',
                    'card_shipping' => 'full',
                    'card_wish'     => 'toggle',
                    'card_wishedIds' => $wishedIds ?? [],
                    'card_action'   => 'quick',
                ], ['saveData' => false]) ?>
                <?php endforeach; ?>
            </div>

            <!-- 페이지네이션 (윈도우: 첫·이전 · 현재±2 · 다음·마지막) -->
            <?php if ($totalPages > 1):
                // 뷰에서 $_GET 직접 사용 대신 명명 변수로 base 쿼리 구성 (보안 규칙 준수)
                $baseQs = array_filter([
                    'keyword'       => $keyword ?? '',
                    'category_id'   => $curCat ?: '',
                    'sort'          => $curSort ?? '',
                    'price_min'     => $priceMin ?? '',
                    'price_max'     => $priceMax ?? '',
                    'only_discount' => ($onlyDiscount ?? false) ? 1 : '',
                ], fn($v) => $v !== '');
                $win   = 2;
                $start = max(1, $currentPage - $win);
                $end   = min($totalPages, $currentPage + $win);
                $pageUrl = fn(int $pg): string => '/shop?' . http_build_query(array_merge($baseQs, ['page' => $pg]));
            ?>
            <nav class="mt-4" aria-label="상품 목록 페이지 이동">
                <ul class="pagination justify-content-center flex-wrap">
                    <li class="page-item <?= $currentPage <= 1 ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= esc($pageUrl(max(1, $currentPage - 1))) ?>" aria-label="이전 페이지"><i class="bi bi-chevron-left"></i></a>
                    </li>

                    <?php if ($start > 1): ?>
                    <li class="page-item"><a class="page-link" href="<?= esc($pageUrl(1)) ?>">1</a></li>
                    <?php if ($start > 2): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
                    <?php endif; ?>

                    <?php for ($pg = $start; $pg <= $end; $pg++): ?>
                    <li class="page-item <?= $pg === $currentPage ? 'active' : '' ?>">
                        <a class="page-link" href="<?= esc($pageUrl($pg)) ?>"<?= $pg === $currentPage ? ' aria-current="page"' : '' ?>><?= $pg ?></a>
                    </li>
                    <?php endfor; ?>

                    <?php if ($end < $totalPages): ?>
                    <?php if ($end < $totalPages - 1): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
                    <li class="page-item"><a class="page-link" href="<?= esc($pageUrl($totalPages)) ?>"><?= $totalPages ?></a></li>
                    <?php endif; ?>

                    <li class="page-item <?= $currentPage >= $totalPages ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= esc($pageUrl(min($totalPages, $currentPage + 1))) ?>" aria-label="다음 페이지"><i class="bi bi-chevron-right"></i></a>
                    </li>
                </ul>
            </nav>
            <?php endif; ?>

            <?php endif; ?>

            <!-- 카테고리 FAQ (랜딩) -->
            <?php if (! empty($catLanding['faq'])): ?>
            <div class="mt-5">
                <h2 class="h5 fw-bold mb-3">자주 묻는 질문</h2>
                <div class="accordion" id="catFaqAccordion">
                    <?php foreach ($catLanding['faq'] as $i => $fq): ?>
                    <div class="accordion-item">
                        <h3 class="accordion-header">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                    data-bs-target="#catFaq<?= (int) $i ?>">
                                <?= esc($fq['question']) ?>
                            </button>
                        </h3>
                        <div id="catFaq<?= (int) $i ?>" class="accordion-collapse collapse" data-bs-parent="#catFaqAccordion">
                            <div class="accordion-body small text-muted" style="white-space:pre-line"><?= esc($fq['answer']) ?></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script <?= csp_script_nonce() ?>>
// 가격 필터: 최소 > 최대면 제출 차단 + 인라인 힌트 (조용한 빈 결과 방지)
(function() {
    var form = document.getElementById('filterForm');
    if (! form) return;
    var min  = document.getElementById('priceMin');
    var max  = document.getElementById('priceMax');
    var hint = document.getElementById('priceHint');
    form.addEventListener('submit', function(e) {
        var lo = min.value !== '' ? Number(min.value) : null;
        var hi = max.value !== '' ? Number(max.value) : null;
        if (lo !== null && hi !== null && lo > hi) {
            e.preventDefault();
            hint.classList.remove('d-none');
            max.focus();
        }
    });
    [min, max].forEach(function(el) {
        el.addEventListener('input', function() { hint.classList.add('d-none'); });
    });
})();

// 담기 실패 시 네이티브 alert 대신 버튼 인라인 피드백 (비차단)
function showCartFail(btn, original, message) {
    btn.disabled = false;
    btn.classList.remove('btn-primary');
    btn.classList.add('btn-danger');
    btn.innerHTML = '<i class="bi bi-exclamation-circle"></i> ' + (message || '담기 실패');
    setTimeout(function() {
        btn.innerHTML = original;
        btn.classList.remove('btn-danger');
        btn.classList.add('btn-primary');
    }, 1800);
}

document.querySelectorAll('.btn-quick-cart').forEach(function(btn) {
    btn.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();

        var productId = btn.dataset.productId;
        var csrfName  = btn.dataset.csrf;
        var csrfVal   = btn.dataset.csrfVal;

        btn.disabled = true;
        var original = btn.innerHTML;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';

        fetch('/cart/add', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: 'product_id=' + productId + '&qty=1&' + csrfName + '=' + encodeURIComponent(csrfVal)
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.csrf_hash) {
                document.querySelectorAll('.btn-quick-cart').forEach(function(b) {
                    b.dataset.csrfVal = data.csrf_hash;
                });
            }
            if (data.success) {
                btn.innerHTML = '<i class="bi bi-check2"></i> 담김';
                btn.classList.remove('btn-primary');
                btn.classList.add('btn-success');
                // 카트 카운트 업데이트
                var badge = document.getElementById('cartBadge');
                if (badge && data.cartCount !== undefined) {
                    badge.textContent = data.cartCount;
                    badge.style.display = data.cartCount > 0 ? '' : 'none';
                }
                setTimeout(function() {
                    btn.innerHTML = original;
                    btn.classList.remove('btn-success');
                    btn.classList.add('btn-primary');
                    btn.disabled = false;
                }, 1500);
            } else {
                showCartFail(btn, original, data.message);
            }
        })
        .catch(function() {
            showCartFail(btn, original);
        });
    });
});

document.querySelectorAll('.btn-wish').forEach(function(btn) {
    btn.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();

        if (btn.dataset.loggedin !== 'true') {
            window.location.href = '/auth/login';
            return;
        }

        var slug     = btn.dataset.slug;
        var csrfName = btn.dataset.csrf;
        var csrfVal  = btn.dataset.csrfVal;

        fetch('/shop/' + slug + '/wish', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: csrfName + '=' + encodeURIComponent(csrfVal)
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (!data.success) return;
            var icon = btn.querySelector('i');
            if (data.wished) {
                icon.classList.remove('bi-heart');
                icon.classList.add('bi-heart-fill');
            } else {
                icon.classList.remove('bi-heart-fill');
                icon.classList.add('bi-heart');
            }
            // 접근성 상태 동기화
            btn.setAttribute('aria-pressed', data.wished ? 'true' : 'false');
            var label = data.wished ? '찜 해제' : '찜하기';
            btn.setAttribute('aria-label', label);
            btn.title = label;
            if (data.csrf_hash) btn.dataset.csrfVal = data.csrf_hash;
        })
        .catch(function() {});
    });
});
</script>
<?= $this->endSection() ?>
