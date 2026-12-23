<?php

declare(strict_types=1);

namespace App\Libraries;

use DOMDocument;
use DOMElement;
use ParseError;
use PhpToken;
use ZipArchive;

/**
 * 테마 ZIP 의 파일 내용을 설치 전에 검사한다.
 *
 * 뷰(PHP)는 문법과 위험한 코드를, 정적 파일은 확장자와 실제 내용이 맞는지를 본다.
 * 경로·확장자·필수 파일 검사는 호출하는 쪽(SettingController::uploadTheme)이 맡는다.
 *
 * 뷰에서 쓸 수 있는 함수·메서드·클래스는 허용 목록으로 정한다. 테마에 새 헬퍼가 필요하면 목록에 추가한다.
 * 그래도 샌드박스는 아니다. 뷰는 서버에서 실행되고 모델로 DB 를 읽을 수 있으므로 믿을 수 있는 테마만 올려야 한다.
 */
final class ThemeContentInspector
{
    public const MAX_ENTRIES     = 500;
    public const MAX_ENTRY_BYTES = 5 * 1024 * 1024;
    public const MAX_TOTAL_BYTES = 30 * 1024 * 1024;

    /**
     * 테마 뷰에서 부를 수 있는 함수(소문자). 여기 없는 함수는 모두 막는다.
     *
     * 파일·명령·네트워크·설정에 닿는 함수와, 콜백을 받지만 CALLBACK_FUNCTIONS 에 없는 함수는 넣지 않는다.
     */
    private const ALLOWED_FUNCTIONS = [
        // 문자열
        'addslashes', 'bin2hex', 'chr', 'explode', 'html_entity_decode', 'htmlentities', 'htmlspecialchars',
        'htmlspecialchars_decode', 'implode', 'join', 'lcfirst', 'ltrim', 'mb_convert_case', 'mb_str_pad',
        'mb_str_split', 'mb_strimwidth', 'mb_stripos', 'mb_strlen', 'mb_strpos', 'mb_strrpos', 'mb_strtolower',
        'mb_strtoupper', 'mb_strwidth', 'mb_substr', 'mb_substr_count', 'nl2br', 'number_format', 'ord',
        'preg_match', 'preg_match_all', 'preg_quote', 'preg_replace', 'preg_split', 'printf', 'rtrim', 'sprintf',
        'str_contains', 'str_ends_with', 'str_ireplace', 'str_pad', 'str_repeat', 'str_replace', 'str_split',
        'str_starts_with', 'strcasecmp', 'strcmp', 'strip_tags', 'stripos', 'strlen', 'strnatcasecmp',
        'strnatcmp', 'strncmp', 'strpos', 'strrev', 'strrpos', 'strstr', 'strtolower', 'strtoupper', 'strtr',
        'substr', 'substr_count', 'trim', 'ucfirst', 'ucwords', 'vsprintf', 'wordwrap',
        // 배열
        'array_chunk', 'array_combine', 'array_count_values', 'array_diff', 'array_diff_key',
        'array_fill', 'array_fill_keys', 'array_flip', 'array_intersect', 'array_intersect_key',
        'array_is_list', 'array_key_exists', 'array_key_first', 'array_key_last', 'array_keys', 'array_merge',
        'array_pad', 'array_pop', 'array_product', 'array_push', 'array_rand', 'array_replace', 'array_reverse',
        'array_search', 'array_shift', 'array_slice', 'array_splice', 'array_sum', 'array_unique',
        'array_unshift', 'array_values', 'arsort', 'asort', 'count', 'in_array',
        'krsort', 'ksort', 'range', 'rsort', 'shuffle', 'sort',
        // 숫자·형식·날짜
        'abs', 'ceil', 'floor', 'fmod', 'intdiv', 'max', 'min', 'mt_rand', 'rand', 'random_int', 'round',
        'boolval', 'floatval', 'intval', 'strval', 'is_array', 'is_bool', 'is_float', 'is_int', 'is_null',
        'is_numeric', 'is_object', 'is_string', 'ctype_alnum', 'ctype_alpha', 'ctype_digit',
        'checkdate', 'date', 'gmdate', 'microtime', 'mktime', 'strtotime', 'time',
        // 인코딩·주소·출력 버퍼
        'base64_encode', 'crc32', 'http_build_query', 'json_decode', 'json_encode', 'md5', 'parse_url',
        'rawurldecode', 'rawurlencode', 'sha1', 'uniqid', 'urldecode', 'urlencode', 'ob_end_clean',
        'ob_get_clean',
        // CodeIgniter 헬퍼
        'base_url', 'character_limiter', 'csp_script_nonce', 'csp_style_nonce', 'csrf_field',
        'csrf_hash', 'csrf_header', 'csrf_meta', 'csrf_token', 'current_url', 'ellipsize', 'esc', 'form_close',
        'lang', 'old', 'previous_url', 'route_to', 'session', 'site_url', 'uri_string', 'url_is',
        'url_title', 'url_to', 'validation_errors', 'word_limiter',
        // 사이트 헬퍼
        'asset_url', 'comment_html', 'content_thumb_url', 'html_lang', 'lang_switch_url', 'locale_url',
        'mask_name', 'post_content_html', 'post_excerpt', 'post_read_minutes', 'thumb_url', 'widget_slot',
    ];

    /**
     * 첫 인자가 정해진 형태일 때만 부를 수 있는 함수(소문자)
     */
    private const RESTRICTED_FUNCTIONS = [
        'view'         => 'view',
        'config'       => 'config',
        'service'      => 'service',
        'is_file'      => 'path',
        'filemtime'    => 'path',
        'getimagesize' => 'path',
        'array_column' => 'column',
    ];

    /**
     * array_column() 으로 꺼낼 수 있는 열. 이 함수는 모델의 `__get` 까지 불러 DB 접속 정보도 읽을 수 있다.
     */
    private const ALLOWED_COLUMNS = ['id', 'name', 'title', 'slug', 'url', 'label', 'value', 'count', 'field_type'];

    /**
     * `$this` 에서 부를 수 있는 메서드(소문자)
     */
    private const VIEW_METHODS = ['extend', 'section', 'endsection', 'rendersection', 'include'];

    /**
     * 그 밖의 객체·클래스에서 부를 수 있는 메서드(소문자). 읽기만 하는 것만 넣는다.
     */
    private const ALLOWED_METHODS = [
        '__invoke',
        // 요청·세션·검증·페이지 나누기
        'get', 'getget', 'getlocale', 'geturi', 'getpath', 'getsegment', 'getsegments', 'gettotalsegments',
        'has', 'getflashdata', 'geterror', 'geterrors', 'haserror', 'links', 'simplelinks', 'makelinks',
        'getcurrentpage', 'getpagecount', 'getperpage', 'gettotal', 'getnextpageuri', 'getpreviouspageuri',
        // 날짜
        'format', 'modify', 'diff', 'gettimestamp', 'settimezone', 'humanize', 'todatestring',
        'todatetimestring', 'createfromformat', 'now', 'parse',
        // 모델 조회
        'countallresults', 'findall', 'getbyboard', 'join', 'listpublic', 'searchpublicbytag', 'select',
        'titlesforposts', 'where', 'wherein', 'extractthumbnail', 'splittags', 'cancancel',
        // 사이트 라이브러리
        'apply', 'fields', 'firstimage', 'fromconfig', 'gascript', 'gtmbodyscript', 'gtmheadscript',
        'headscript', 'isnew', 'isproviderusable', 'issuetoken', 'label', 'locales', 'maxbytes', 'maxlabel',
        'organization', 'parseoptions', 'privacynotice', 'render', 'selecturl', 'token', 'tryfrom', 'website',
    ];

    /**
     * 객체에서 읽을 수 있는 속성. 세션 쓰기(`session()->user_role = ...`)나 모델의 `->db->password` 를 막는다.
     */
    private const ALLOWED_PROPERTIES = ['name', 'value', 'notify_new_book', 'notify_order_status', 'notify_subscription'];

    /**
     * 뷰에서 조인할 수 있는 테이블
     */
    private const JOINABLE_TABLES = ['boards', 'board_categories'];

    /**
     * `new` 로 만들 수 있는 클래스(소문자, 전체 이름)
     */
    private const INSTANTIABLE_CLASSES = [
        'datetime', 'datetimeimmutable', 'datetimezone', 'dateinterval', 'codeigniter\i18n\time',
        'app\libraries\inquiryspamguard', 'app\libraries\seohelper', 'app\libraries\seo\jsonldbuilder',
        'app\models\boardcategorymodel', 'app\models\postcommentmodel', 'app\models\postmodel',
        'app\models\seriesmodel',
    ];

    /**
     * 테마 뷰에서 쓸 수 있는 클래스(소문자, 전체 이름)
     */
    private const ALLOWED_CLASSES = [
        'datetime', 'datetimeimmutable', 'datetimezone', 'dateinterval', 'codeigniter\i18n\time', 'config\i18n',
        'app\controllers\front\newslettercontroller', 'app\controllers\front\socialauthcontroller',
        'app\enums\childagegroup', 'app\libraries\boardskin', 'app\libraries\fileuploader',
        'app\libraries\gradeservice', 'app\libraries\imagecaption', 'app\libraries\inquiryform',
        'app\libraries\inquiryspamguard', 'app\libraries\newslettermailer', 'app\libraries\seohelper',
        'app\libraries\seo\jsonldbuilder', 'app\libraries\thumbnailservice', 'app\models\boardcategorymodel',
        'app\models\bookseriesmodel', 'app\models\brunchbookmodel', 'app\models\giftcodemodel',
        'app\models\ordermodel', 'app\models\postcommentmodel', 'app\models\postmodel',
        'app\models\seriesmodel', 'app\models\subscriptionmodel',
    ];

    /**
     * 콜백을 받는 함수(소문자)와 콜백 인자의 순서. 콜백은 내용을 확인할 수 있는 형태만 허용한다.
     */
    private const CALLBACK_FUNCTIONS = [
        'array_map'             => 0,
        'ob_start'              => 0,
        'array_filter'          => 1,
        'array_reduce'          => 1,
        'usort'                 => 1,
        'uasort'                => 1,
        'uksort'                => 1,
        'preg_replace_callback' => 1,
        'array_find'            => 1,
        'array_find_key'        => 1,
        'array_any'             => 1,
        'array_all'             => 1,
    ];

    /**
     * 배열·객체 형 변환은 `->` 없이 객체의 보호된 속성을 꺼내므로 막는다.
     * 같은 이유로 객체도 받는 array_walk()·current()·end()·key()·next()·prev()·reset() 과
     * 속성 인자를 배열로 바꾸는 anchor()·form_open() 은 허용 함수에 넣지 않는다.
     */
    private const DENIED_TOKENS = [
        T_ARRAY_CAST, T_OBJECT_CAST,
        T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_HALT_COMPILER, T_GLOBAL, T_GOTO,
        T_NAMESPACE, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_CLONE,
    ];

    private const IMAGE_TYPES = [
        'png'  => IMAGETYPE_PNG,
        'jpg'  => IMAGETYPE_JPEG,
        'jpeg' => IMAGETYPE_JPEG,
        'gif'  => IMAGETYPE_GIF,
        'webp' => IMAGETYPE_WEBP,
    ];
    private const SIGNATURES = [
        'woff'  => ['wOFF'],
        'woff2' => ['wOF2'],
        'ttf'   => ["\x00\x01\x00\x00", 'true', 'OTTO'],
        'ico'   => ["\x00\x00\x01\x00", "\x89PNG"],
    ];
    private const TEXT_EXTENSIONS     = ['css', 'js', 'json', 'map', 'svg'];
    private const DENIED_SVG_ELEMENTS = ['script', 'foreignobject', 'iframe', 'object', 'embed', 'handler'];

    /**
     * ZIP 전체를 검사한다. 디스크에는 아무것도 쓰지 않는다.
     *
     * @return string|null 문제가 있으면 사용자에게 보일 메시지, 없으면 null
     */
    public function inspect(ZipArchive $zip): ?string
    {
        if ($zip->numFiles > self::MAX_ENTRIES) {
            return 'ZIP 항목은 ' . self::MAX_ENTRIES . '개 이하여야 합니다.';
        }

        $total = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);

            if (! $this->isSafeName($name)) {
                return '잘못된 경로입니다: ' . (string) json_encode($name, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            }
            if (str_ends_with($name, '/')) {
                continue;
            }

            // ZIP 에 적힌 크기를 믿지 않고 실제로 푼 바이트를 센다(압축 폭탄 방어)
            $content = $zip->getFromIndex($i, self::MAX_ENTRY_BYTES + 1);
            if ($content === false) {
                return "파일을 읽을 수 없습니다(암호화·손상): {$name}";
            }
            if (strlen($content) > self::MAX_ENTRY_BYTES) {
                return '파일은 ' . (self::MAX_ENTRY_BYTES >> 20) . "MB 이하여야 합니다: {$name}";
            }

            $total += strlen($content);
            if ($total > self::MAX_TOTAL_BYTES) {
                return '압축을 푼 전체 크기는 ' . (self::MAX_TOTAL_BYTES >> 20) . 'MB 이하여야 합니다.';
            }

            $error = $this->inspectFile($name, $content);
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /**
     * 검사한 이름과 디스크에 풀리는 경로가 달라질 수 있는 이름을 거른다(`./views/a.php`, `Views/a.php`).
     */
    private function isSafeName(string $name): bool
    {
        $segments = explode('/', str_ends_with($name, '/') ? substr($name, 0, -1) : $name);
        $root     = strtolower($segments[0]);

        return preg_match('/[\x00-\x1f\x7f\\\\:]/', $name) === 0
            && array_intersect($segments, ['', '.', '..']) === []
            && (! in_array($root, ['views', 'public'], true) || $root === $segments[0]);
    }

    /**
     * 파일 하나를 검사한다. views/, public/ 밖의 파일은 설치되지 않으므로 통과시킨다.
     */
    public function inspectFile(string $name, string $content): ?string
    {
        $reason = match (true) {
            str_starts_with($name, 'views/')  => $this->inspectView($content),
            str_starts_with($name, 'public/') => $this->inspectPublic(
                strtolower(pathinfo($name, PATHINFO_EXTENSION)),
                $content,
            ),
            default => null,
        };

        return $reason === null ? null : "테마 내용 검사 실패 ({$name}): {$reason}";
    }

    private function inspectView(string $content): ?string
    {
        try {
            $all = PhpToken::tokenize($content, TOKEN_PARSE);
        } catch (ParseError $e) {
            return "PHP 문법 오류 {$e->getLine()}행 - {$e->getMessage()}";
        }

        $tokens = array_values(array_filter($all, static fn (PhpToken $token): bool => ! $token->isIgnorable()
            || $token->is(T_OPEN_TAG)));
        $closures = $this->closureVariables($tokens);
        $imports  = $this->imports($tokens);

        foreach ($tokens as $i => $token) {
            $reason = $this->inspectConstruct($tokens, $i)
                ?? $this->inspectProperty($tokens, $i)
                ?? $this->inspectClass($tokens, $i, $imports)
                ?? $this->inspectCall($tokens, $i, $closures, $imports);

            if ($reason !== null) {
                return "{$token->line}행 {$reason}";
            }
        }

        return null;
    }

    /**
     * 호출·클래스가 아닌 금지 문법을 찾는다.
     *
     * @param list<PhpToken> $tokens
     */
    private function inspectConstruct(array $tokens, int $i): ?string
    {
        $token = $tokens[$i];

        if ($token->is(self::DENIED_TOKENS) && ! $this->isMember($tokens, $i)) {
            return "사용할 수 없는 구문: {$token->text}";
        }

        return match (true) {
            $token->text === '`'                                                           => '사용할 수 없는 구문: 백틱 명령 실행',
            $token->text === '$', $token->is(T_DOLLAR_OPEN_CURLY_BRACES)                   => '사용할 수 없는 구문: 가변 변수',
            $token->is(T_VARIABLE) && preg_match('/^\$(_|GLOBALS$)/', $token->text) === 1  => "사용할 수 없는 변수: {$token->text}",
            $token->is(T_INLINE_HTML) && preg_match('/<\?(?!xml\b)/i', $token->text) === 1 => '짧은 여는 태그(<?)는 <?php 로 바꿔야 합니다.',
            $token->is(T_NAME_RELATIVE)                                                    => '사용할 수 없는 구문: namespace\\ 이름',
            $token->text === '|>'                                                          => '사용할 수 없는 구문: 파이프 연산자(|>)',
            // $this 를 다른 변수에 담으면 renderString 같은 메서드를 확인할 수 없다
            $token->is(T_VARIABLE) && $token->text === '$this' && ! (($tokens[$i + 1] ?? null)?->is(T_OBJECT_OPERATOR)
                && $this->isCharacter($tokens[$i + 3] ?? null, '(')) => '$this 는 $this->include(...) 같은 메서드 호출로만 쓸 수 있습니다.',
            default                                                  => null,
        };
    }

    /**
     * 허용 목록에 없는 속성 접근을 찾는다. 문자열 속 `"$model->db"` 도 같은 토큰으로 나온다.
     *
     * @param list<PhpToken> $tokens
     */
    private function inspectProperty(array $tokens, int $i): ?string
    {
        $isStatic = $tokens[$i]->is(T_DOUBLE_COLON);
        $name     = $tokens[$i + 1] ?? null;
        if ($name === null || ! ($isStatic || $tokens[$i]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]))
                           || $this->isCharacter($tokens[$i + 2] ?? null, '(')) {
            return null;
        }

        // 클래스 상수는 읽기만 되므로 클래스 이름만 확인하면 된다
        $isAllowed = $isStatic
            ? $name->is([T_STRING, T_CLASS])
            : $name->is(T_STRING) && in_array($name->text, self::ALLOWED_PROPERTIES, true)
                && ($tokens[$i - 1] ?? null)?->is(T_VARIABLE);

        return $isAllowed ? null : "테마에서 허용하지 않은 속성: {$name->text}";
    }

    /**
     * 허용 목록에 없는 클래스와, 이름을 알 수 없는 클래스를 찾는다.
     *
     * @param list<PhpToken>        $tokens
     * @param array<string, string> $imports
     */
    private function inspectClass(array $tokens, int $i, array $imports): ?string
    {
        $token = $tokens[$i];

        if ($token->is(T_USE) && ! $this->isCharacter($tokens[$i + 1] ?? null, '(')) {
            $name = $tokens[$i + 1] ?? null;
            if ($name === null || ! $name->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                               || ! ($this->isCharacter($tokens[$i + 2] ?? null, ';') || ($tokens[$i + 2] ?? null)?->is(T_CLOSE_TAG))) {
                return 'use 는 `use 전체\클래스이름;` 형태로 하나씩만 쓸 수 있습니다.';
            }

            return in_array($this->normalize($name->text), self::ALLOWED_CLASSES, true)
                ? null
                : "테마에서 허용하지 않은 클래스: {$name->text}";
        }

        $position = match (true) {
            $token->is(T_NEW)          => $i + 1,
            $token->is(T_DOUBLE_COLON) => $i - 1,
            default                    => null,
        };
        if ($position === null) {
            return null;
        }

        $class = $tokens[$position] ?? null;
        if ($class === null || ! $class->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) || $this->isMember($tokens, $position)) {
            return '이름을 확인할 수 없는 클래스는 쓸 수 없습니다.';
        }

        $allowed = $token->is(T_NEW) ? self::INSTANTIABLE_CLASSES : self::ALLOWED_CLASSES;

        return in_array($this->className($class, $imports), $allowed, true)
            ? null
            : "테마에서 허용하지 않은 클래스: {$class->text}";
    }

    /**
     * 허용 목록에 없는 함수·메서드 호출과, 이름을 알 수 없는 동적 호출을 찾는다.
     *
     * @param list<PhpToken>        $tokens
     * @param array<string, bool>   $closures
     * @param array<string, string> $imports
     */
    private function inspectCall(array $tokens, int $i, array $closures, array $imports): ?string
    {
        // 문자열 안의 괄호("$name(")는 호출이 아니므로 글자가 아니라 토큰 종류로 본다
        if (! $this->isCharacter($tokens[$i + 1] ?? null, '(')) {
            return null;
        }

        $token = $tokens[$i];

        if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_VARIABLE]) || in_array($token->text, [')', ']', '}', '"'], true)) {
            $isClosure = $token->is(T_VARIABLE) && ($closures[$token->text] ?? false) && ! $this->isMember($tokens, $i);

            return $isClosure || $this->isControlParenthesis($tokens, $i)
                ? null
                : '이름을 확인할 수 없는 동적 호출은 쓸 수 없습니다. 전달받은 클로저는 $변수->__invoke(...) 로 호출하세요.';
        }

        $name = $this->normalize($token->text);

        if ($this->isMember($tokens, $i)) {
            $isView = $tokens[$i - 2]->text === '$this';
            if (! in_array($name, $isView ? self::VIEW_METHODS : self::ALLOWED_METHODS, true)) {
                return "테마에서 허용하지 않은 메서드: {$token->text}()";
            }
            if ($name === 'include' && count($this->arguments($tokens, $i + 1)) > 1) {
                return '$this->include() 에는 뷰 이름만 넘길 수 있습니다.';
            }

            return $isView
                ? (in_array($name, ['include', 'extend'], true) ? $this->inspectFirstArgument('view', $tokens, $i + 1, $imports) : null)
                : $this->inspectMethodArguments($name, $tokens, $i, $imports);
        }

        if (! $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
            || (($tokens[$i - 1] ?? null)?->is([T_FUNCTION, T_NEW]) ?? false)) {
            return null;
        }

        return match (true) {
            isset(self::CALLBACK_FUNCTIONS[$name])         => $this->inspectCallback($tokens, $i + 1, self::CALLBACK_FUNCTIONS[$name], $closures),
            isset(self::RESTRICTED_FUNCTIONS[$name])       => $this->inspectFirstArgument(self::RESTRICTED_FUNCTIONS[$name], $tokens, $i + 1, $imports),
            in_array($name, self::ALLOWED_FUNCTIONS, true) => null,
            default                                        => "테마에서 허용하지 않은 함수: {$token->text}()",
        };
    }

    /**
     * 이름만으로는 안전하다고 볼 수 없는 메서드의 인자를 제한한다.
     *
     * getGet() 은 둘째 인자로 FILTER_CALLBACK 을 받아 아무 함수나 실행할 수 있고, 쿼리 빌더는 원시 SQL 을 받는다.
     *
     * @param list<PhpToken>        $tokens
     * @param array<string, string> $imports
     */
    private function inspectMethodArguments(string $name, array $tokens, int $i, array $imports): ?string
    {
        $arguments = $this->arguments($tokens, $i + 1);
        $isStatic  = $tokens[$i - 1]->is(T_DOUBLE_COLON);

        foreach ($arguments as $argument) {
            // 클래스::메서드(...) 는 콜백으로만 의미가 있고 인자를 넘기지 않는다
            $isFirstClass = $isStatic && count($argument) === 1 && $argument[0]->is(T_ELLIPSIS);
            if (! $isFirstClass && $this->isSpreadOrNamed($argument)) {
                return '메서드에는 펼침(...)이나 이름 붙인 인자를 쓸 수 없습니다.';
            }
        }

        // ThumbnailService::select() 는 쿼리 빌더와 이름만 같다
        if ($isStatic && $name === 'select' && $this->className($tokens[$i - 2], $imports) === 'app\libraries\thumbnailservice') {
            return null;
        }

        $count   = count($arguments);
        $column  = '[A-Za-z_]\w*(\.[A-Za-z_]\w*)?';
        $isValid = match ($name) {
            'get', 'getget', 'getflashdata' => $count <= 1,
            'where', 'wherein'              => $count === 2 && $this->literalMatches($arguments[0], "/^{$column}$/D"),
            'select'                        => $count === 1
                && $this->literalMatches($arguments[0], "/^{$column}( AS \\w+)?(, ?{$column}( AS \\w+)?)*$/Di"),
            'join' => $count >= 2 && $count <= 3
                && $this->literalMatches($arguments[0], '/^(' . implode('|', self::JOINABLE_TABLES) . ')$/D')
                && $this->literalMatches($arguments[1], "/^{$column} = {$column}$/D")
                && $this->literalMatches($arguments[2] ?? null, '/^(left|inner)$/D', true),
            default => true,
        };

        return $isValid ? null : "테마에서 허용하지 않은 인자: {$name}()";
    }

    /**
     * 인자가 이스케이프 없는 고정 문자열 하나이고 형식에 맞는지 본다.
     *
     * @param list<PhpToken>|null $argument
     */
    private function literalMatches(?array $argument, string $pattern, bool $isOptional = false): bool
    {
        if ($argument === null) {
            return $isOptional;
        }

        return count($argument) === 1 && $argument[0]->is(T_CONSTANT_ENCAPSED_STRING)
            && preg_match($pattern, substr($argument[0]->text, 1, -1)) === 1;
    }

    /**
     * @param list<non-empty-list<PhpToken>> $arguments
     */
    private function hasOnlyAllowedColumns(array $arguments): bool
    {
        $pattern = '/^(?:' . implode('|', self::ALLOWED_COLUMNS) . ')$/D';

        return $this->literalMatches($arguments[1] ?? null, $pattern)
            && $this->literalMatches($arguments[2] ?? null, $pattern, true);
    }

    /**
     * `FCPATH . '...' . $변수` 처럼 이어 붙이기만 한 경로인지 본다.
     *
     * 삼항·논리 연산자가 섞이면 결과가 FCPATH 로 시작한다고 볼 수 없다(원격 주소도 열 수 있다).
     * 한계: 변수에 담긴 `..` 는 실행 전에 알 수 없다. 이 경로로는 파일의 존재·수정 시각·이미지 크기만 알 수 있다.
     *
     * @param list<PhpToken> $argument
     */
    private function isPublicPath(array $argument): bool
    {
        if (($argument[0] ?? null)?->text !== 'FCPATH' || ! $this->isCharacter($argument[1] ?? null, '.')) {
            return false;
        }

        $depth = 0;

        foreach ($argument as $token) {
            $change = $this->depthChange($token);
            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/\.\.|\\\\/', $token->text) === 1) {
                return false;
            }
            if ($depth === 0 && $change === 0 && ! $this->isCharacter($token, '.')
                && ! $token->is([T_VARIABLE, T_STRING, T_CONSTANT_ENCAPSED_STRING])) {
                return false;
            }
            $depth += $change;
        }

        return true;
    }

    /**
     * 무엇을 여는지 파일만 보고 알 수 있도록 첫 인자의 형태를 제한한다.
     *
     * @param list<PhpToken>        $tokens
     * @param array<string, string> $imports
     */
    private function inspectFirstArgument(string $rule, array $tokens, int $open, array $imports): ?string
    {
        $arguments = $this->arguments($tokens, $open);
        $argument  = $arguments[0] ?? [];
        $first     = $argument[0] ?? null;

        foreach ($arguments as $item) {
            if ($this->isSpreadOrNamed($item)) {
                return '이 함수에는 펼침(...)이나 이름 붙인 인자를 쓸 수 없습니다.';
            }
        }

        // 셋째 인자(옵션)로 캐시 이름을 정하면 사이트 설정 캐시를 덮어쓸 수 있다
        if ($rule === 'view' && count($arguments) > 2) {
            return '뷰에는 이름과 데이터만 넘길 수 있습니다.';
        }

        $literal = count($argument) === 1 && $first !== null && $first->is(T_CONSTANT_ENCAPSED_STRING)
            ? substr($first->text, 1, -1)
            : '';

        return match ($rule) {
            // 확장자나 .. 를 허용하면 업로드된 이미지를 PHP 로 실행시킬 수 있다
            'view' => preg_match('/^[A-Za-z0-9_\/-]+$/D', $literal) === 1
                ? null
                : '뷰 이름은 확장자 없는 고정 문자열로만 쓸 수 있습니다.',
            'config' => count($argument) === 3 && $first !== null && $this->className($first, $imports) === 'config\i18n'
                && $argument[1]->is(T_DOUBLE_COLON) && strtolower($argument[2]->text) === 'class'
                ? null
                : 'config() 는 \Config\I18n::class 만 쓸 수 있습니다.',
            'service' => $literal === 'request' ? null : "service() 는 'request' 만 쓸 수 있습니다.",
            'column'  => $this->hasOnlyAllowedColumns($arguments)
                ? null
                : 'array_column() 의 열은 ' . implode(', ', self::ALLOWED_COLUMNS) . ' 만 고정 문자열로 쓸 수 있습니다.',
            default => $this->isPublicPath($argument)
                ? null
                : "파일 확인 함수의 경로는 FCPATH . '...' 처럼 이어 붙인 값만 쓸 수 있습니다.",
        };
    }

    /**
     * 콜백 인자가 클로저, 클로저 변수, 허용된 함수 이름, `이름(...)`, null 중 하나인지 본다.
     *
     * @param list<PhpToken>      $tokens
     * @param array<string, bool> $closures
     */
    private function inspectCallback(array $tokens, int $open, int $position, array $closures): ?string
    {
        // func(...) 는 호출이 아니라 클로저를 만드는 문법이다
        if (($tokens[$open + 1] ?? null)?->is(T_ELLIPSIS) && $this->isCharacter($tokens[$open + 2] ?? null, ')')) {
            return '콜백을 받는 함수는 (...) 형태로 쓸 수 없습니다.';
        }

        $arguments = $this->arguments($tokens, $open);

        foreach ($arguments as $argument) {
            if ($this->isSpreadOrNamed($argument)) {
                return '콜백을 받는 함수에는 펼침(...)이나 이름 붙인 인자를 쓸 수 없습니다.';
            }
        }

        $callback = $arguments[$position] ?? null;
        if ($callback === null) {
            return null;
        }

        $first = $callback[0];
        $count = count($callback);

        if ($this->closureEnd($callback, 0) === $count - 1) {
            return null;
        }

        // 이름(...), 클래스::메서드(...) — 이름 자체는 inspectCall·inspectClass 가 따로 검사한다
        $isStatic = $count === 6 && $callback[1]->is(T_DOUBLE_COLON) && $callback[2]->is(T_STRING);
        if (($count === 4 || $isStatic) && $first->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
            && $this->isCharacter($callback[$count - 3], '(') && $callback[$count - 2]->is(T_ELLIPSIS)
            && $this->isCharacter($callback[$count - 1], ')')) {
            return null;
        }

        if ($count === 1) {
            if (strtolower($first->text) === 'null' || ($first->is(T_VARIABLE) && ($closures[$first->text] ?? false))) {
                return null;
            }

            if ($first->is(T_CONSTANT_ENCAPSED_STRING)) {
                $name = strtolower(substr($first->text, 1, -1));

                return in_array($name, self::ALLOWED_FUNCTIONS, true) ? null : "콜백으로 사용할 수 없는 함수: {$name}";
            }
        }

        return '콜백은 클로저나 허용된 함수 이름만 쓸 수 있습니다.';
    }

    /**
     * $start 에서 시작하는 클로저의 마지막 토큰 위치. 클로저가 아니면 null.
     *
     * `function () {} ? 'system' : 1` 처럼 뒤에 식이 이어지는지는 호출하는 쪽이 이 위치로 판단한다.
     *
     * @param list<PhpToken> $tokens
     */
    private function closureEnd(array $tokens, int $start): ?int
    {
        if (($tokens[$start] ?? null)?->is(T_STATIC)) {
            $start++;
        }

        $token = $tokens[$start] ?? null;
        $count = count($tokens);

        // 화살표 함수의 본문은 식이 끝나는 곳까지 이어진다
        if ($token?->is(T_FN)) {
            $depth = 0;

            for ($i = $start; $i < $count; $i++) {
                $change = $this->depthChange($tokens[$i]);
                if ($depth + $change < 0 || ($depth === 0 && ($this->isCharacter($tokens[$i], ',')
                    || $this->isCharacter($tokens[$i], ';') || $tokens[$i]->is(T_CLOSE_TAG)))) {
                    return $i - 1;
                }
                $depth += $change;
            }

            return $count - 1;
        }
        if (! $token?->is(T_FUNCTION)) {
            return null;
        }

        $depth  = 0;
        $isBody = false;

        for ($i = $start; $i < $count; $i++) {
            $isBody = $isBody || ($depth === 0 && $this->isCharacter($tokens[$i], '{'));
            $depth += $this->depthChange($tokens[$i]);

            if ($isBody && $depth === 0) {
                return $i;
            }
        }

        return null;
    }

    /**
     * 여는 괄호 뒤의 인자를 쉼표 단위 토큰 묶음으로 나눈다.
     *
     * @param list<PhpToken> $tokens
     *
     * @return list<non-empty-list<PhpToken>>
     */
    private function arguments(array $tokens, int $open): array
    {
        $arguments = [];
        $current   = [];
        $depth     = 0;

        for ($i = $open + 1, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];

            if ($depth === 0 && ($this->isCharacter($token, ',') || $this->isCharacter($token, ')'))) {
                if ($current !== []) {
                    $arguments[] = $current;
                }
                if ($token->text === ')') {
                    break;
                }
                $current = [];

                continue;
            }

            $depth += $this->depthChange($token);
            $current[] = $token;
        }

        return $arguments;
    }

    /**
     * `...$값` 이나 `이름: $값` 인자인지 본다. 이런 인자는 몇 번째 자리에 무엇이 들어갈지 알 수 없다.
     *
     * @param non-empty-list<PhpToken> $argument
     */
    private function isSpreadOrNamed(array $argument): bool
    {
        return $argument[0]->is(T_ELLIPSIS) || $this->isCharacter($argument[1] ?? null, ':');
    }

    /**
     * 괄호를 여는 토큰이면 1, 닫는 토큰이면 -1
     */
    private function depthChange(PhpToken $token): int
    {
        return match ($token->id) {
            ord('('), ord('['), ord('{'), T_CURLY_OPEN, T_ATTRIBUTE => 1,
            ord(')'), ord(']'), ord('}')                            => -1,
            default                                                 => 0,
        };
    }

    /**
     * `use App\Models\PostModel;` 로 들여온 짧은 이름 => 전체 이름(소문자)
     *
     * @param list<PhpToken> $tokens
     *
     * @return array<string, string>
     */
    private function imports(array $tokens): array
    {
        $imports = [];

        foreach ($tokens as $i => $token) {
            $name = $tokens[$i + 1] ?? null;
            if ($token->is(T_USE) && $name !== null && $name->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $full                                                   = $this->normalize($name->text);
                $imports[substr($full, (int) strrpos($full, '\\') + 1)] = $full;
            }
        }

        return $imports;
    }

    /**
     * @param array<string, string> $imports
     */
    private function className(PhpToken $token, array $imports): string
    {
        $name = $this->normalize($token->text);

        return $token->is(T_STRING) ? $imports[$name] ?? $name : $name;
    }

    /**
     * `->`, `?->`, `::` 뒤에 오는 이름인지 본다.
     *
     * @param list<PhpToken> $tokens
     */
    private function isMember(array $tokens, int $i): bool
    {
        return ($tokens[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) ?? false;
    }

    /**
     * 같은 파일에서 항상 클로저인 변수 목록.
     *
     * 첫 등장이 반드시 실행되는 클로저 대입이고, 그 뒤로도 클로저 대입·호출·메서드 호출·`use (...)`·콜백 인자로만
     * 쓰인 변수만 true 다. 매개변수, foreach, 구조 분해, 참조처럼 다른 값이 들어올 수 있는 자리에 한 번이라도
     * 나오면 false. 조건부 대입이면 다른 뷰가 넘긴 문자열이 남아 있을 수 있어 대입한 블록 안에서만 인정한다.
     *
     * @param list<PhpToken> $tokens
     *
     * @return array<string, bool>
     */
    private function closureVariables(array $tokens): array
    {
        $safePositions = $this->readOnlyPositions($tokens);
        $blockEnds     = $this->blockEnds($tokens);
        $closures      = [];
        $validUntil    = [];

        foreach ($tokens as $i => $token) {
            if (! $token->is(T_VARIABLE)) {
                continue;
            }

            $name         = $token->text;
            $isAssignment = $this->isCharacter($tokens[$i + 1] ?? null, '=') && $this->isClosureStatement($tokens, $i + 2);

            if (! isset($validUntil[$name])) {
                $isStatement       = $this->startsStatement($tokens, $i);
                $closures[$name]   = $isAssignment && $isStatement;
                $validUntil[$name] = $blockEnds[$i];

                continue;
            }

            $isSafe = $isAssignment
                || isset($safePositions[$i])
                || $this->isCharacter($tokens[$i + 1] ?? null, '(')
                || (($tokens[$i + 1] ?? null)?->is(T_OBJECT_OPERATOR) ?? false);

            $closures[$name] = $closures[$name] && $isSafe && $i < $validUntil[$name];
        }

        return $closures;
    }

    /**
     * 문장의 첫 토큰인지 본다. 삼항 연산자의 `:` 뒤는 조건부라 문장 시작이 아니다.
     *
     * @param list<PhpToken> $tokens
     */
    private function startsStatement(array $tokens, int $i): bool
    {
        $previous = $tokens[$i - 1] ?? null;

        return $previous === null || $previous->is(T_OPEN_TAG)
                                  || in_array($previous->id, [ord(';'), ord('{'), ord('}')], true)
                                  || ($this->isCharacter($previous, ':') && $this->controlKeyword($tokens, $i - 2) !== null);
    }

    /**
     * $start 부터 문장 끝까지가 클로저 하나뿐인지 본다.
     *
     * @param list<PhpToken> $tokens
     */
    private function isClosureStatement(array $tokens, int $start): bool
    {
        $end  = $this->closureEnd($tokens, $start);
        $next = $end === null ? null : ($tokens[$end + 1] ?? null);

        return $next !== null && ($this->isCharacter($next, ';') || $next->is(T_CLOSE_TAG));
    }

    /**
     * 토큰마다 그 토큰을 감싼 블록(괄호, 중괄호, `if: endif` 형태)이 끝나는 위치.
     *
     * switch 안은 앞 문장이 실행됐다고 볼 수 없어 0 으로 둔다.
     *
     * @param list<PhpToken> $tokens
     *
     * @return array<int, int>
     */
    private function blockEnds(array $tokens): array
    {
        $enclosing = [];
        $closedAt  = [];
        $stack     = [];

        foreach ($tokens as $i => $token) {
            $change  = $this->depthChange($token);
            $control = $this->isCharacter($token, '{') || $this->isCharacter($token, ':')
                ? $this->controlKeyword($tokens, $i - 1)
                : null;
            $isAlternative = $control !== null && $this->isCharacter($token, ':');

            // elseif:·else: 는 앞 블록을 닫고 새로 연다
            if ($stack !== [] && ($change < 0 || $token->is([T_ENDIF, T_ENDFOR, T_ENDFOREACH, T_ENDWHILE, T_ENDSWITCH])
                                              || ($isAlternative && $control->is([T_ELSEIF, T_ELSE])))) {
                $closedAt[array_pop($stack)] ??= $i;
            }

            $enclosing[$i] = $stack === [] ? null : $stack[count($stack) - 1];

            if ($change > 0 || $isAlternative) {
                $stack[] = $i;
            }
            if ($control !== null && $control->is(T_SWITCH)) {
                $closedAt[$i] = 0;
            }
        }

        return array_map(
            static fn (?int $opener): int => $opener === null ? PHP_INT_MAX : ($closedAt[$opener] ?? PHP_INT_MAX),
            $enclosing,
        );
    }

    /**
     * 값이 바뀌지 않는 읽기 자리: 클로저의 `use ($a, $b)` 와 콜백 인자.
     *
     * @param list<PhpToken> $tokens
     *
     * @return array<int, true>
     */
    private function readOnlyPositions(array $tokens): array
    {
        $positions = [];

        foreach ($tokens as $i => $token) {
            if ($token->is(T_USE) && $this->isCharacter($tokens[$i + 1] ?? null, '(')) {
                for ($j = $i + 2; isset($tokens[$j]) && $tokens[$j]->text !== ')'; $j++) {
                    if ($tokens[$j]->is(T_VARIABLE) && $tokens[$j - 1]->text !== '&') {
                        $positions[$j] = true;
                    }
                }

                continue;
            }

            $position = $token->is([T_STRING, T_NAME_FULLY_QUALIFIED])
                ? (self::CALLBACK_FUNCTIONS[$this->normalize($token->text)] ?? null)
                : null;
            if ($position === null || ! $this->isCharacter($tokens[$i + 1] ?? null, '(')
                                   || $this->isMember($tokens, $i) || ($tokens[$i - 1] ?? null)?->is([T_FUNCTION, T_NEW])) {
                continue;
            }

            $callback = $this->arguments($tokens, $i + 1)[$position] ?? [];
            if (count($callback) === 1) {
                $positions[(int) array_search($callback[0], $tokens, true)] = true;
            }
        }

        return $positions;
    }

    /**
     * `if (...) (...)` 처럼 제어문의 닫는 괄호인지 본다.
     *
     * @param list<PhpToken> $tokens
     */
    private function isControlParenthesis(array $tokens, int $close): bool
    {
        return $this->isCharacter($tokens[$close], ')') && $this->controlKeyword($tokens, $close) !== null;
    }

    /**
     * $end 에서 끝나는 `if (...)`, `else` 등의 제어문 키워드 토큰. 제어문이 아니면 null.
     *
     * @param list<PhpToken> $tokens
     */
    private function controlKeyword(array $tokens, int $end): ?PhpToken
    {
        $token = $tokens[$end] ?? null;
        if ($token === null || $token->is(T_ELSE)) {
            return $token;
        }
        if (! $this->isCharacter($token, ')')) {
            return null;
        }

        $depth = 0;

        for ($i = $end; $i >= 0; $i--) {
            $depth += match ($tokens[$i]->id) {
                ord(')') => 1,
                ord('(') => -1,
                default  => 0,
            };

            if ($depth === 0) {
                $keyword = $tokens[$i - 1] ?? null;

                return $keyword?->is([T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH]) ? $keyword : null;
            }
        }

        return null;
    }

    /**
     * 문자열 속 글자가 아니라 문법 기호인 한 글자 토큰인지 본다.
     */
    private function isCharacter(?PhpToken $token, string $character): bool
    {
        return $token?->id === ord($character);
    }

    private function normalize(string $name): string
    {
        return strtolower(ltrim($name, '\\'));
    }

    private function inspectPublic(string $extension, string $content): ?string
    {
        $isText = in_array($extension, self::TEXT_EXTENSIONS, true);

        if (str_contains(strtolower($content), strtolower('<?php')) || ($isText && str_contains($content, '<?='))) {
            return 'PHP 코드가 들어 있습니다.';
        }
        if ($isText && str_contains($content, "\0")) {
            return '텍스트 파일이 아닙니다.';
        }

        $isValid = match (true) {
            isset(self::IMAGE_TYPES[$extension]) => $this->imageType($content) === self::IMAGE_TYPES[$extension],
            isset(self::SIGNATURES[$extension])  => in_array(substr($content, 0, 4), self::SIGNATURES[$extension], true),
            $extension === 'eot'                 => substr($content, 34, 2) === 'LP',
            $extension === 'json'                => json_decode($content) !== null || trim($content) === 'null',
            default                              => true,
        };

        if (! $isValid) {
            return "내용이 .{$extension} 형식이 아닙니다.";
        }

        return $extension === 'svg' ? $this->inspectSvg($content) : null;
    }

    private function imageType(string $content): ?int
    {
        // 깨진 이미지의 경고가 예외로 바뀌지 않도록 이 호출 동안만 무시한다
        set_error_handler(static fn (): bool => true);

        try {
            $info = getimagesizefromstring($content);
        } finally {
            restore_error_handler();
        }

        return $info === false ? null : $info[2];
    }

    private function inspectSvg(string $content): ?string
    {
        if (str_contains(strtolower($content), strtolower('<!DOCTYPE')) || str_contains(strtolower($content), strtolower('<!ENTITY'))) {
            return 'SVG 에 DOCTYPE·ENTITY 선언을 쓸 수 없습니다.';
        }

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument();
        $isLoaded = $content !== '' && $document->loadXML($content, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $isLoaded || strtolower((string) $document->documentElement?->localName) !== 'svg') {
            return '올바른 SVG 파일이 아닙니다.';
        }

        /** @var DOMElement $element */
        foreach ($document->getElementsByTagName('*') as $element) {
            if (in_array(strtolower((string) $element->localName), self::DENIED_SVG_ELEMENTS, true)) {
                return "SVG 에 쓸 수 없는 요소: <{$element->localName}>";
            }

            foreach ($element->attributes as $attribute) {
                $value = strtolower((string) preg_replace('/[\x00-\x20]+/', '', (string) $attribute->nodeValue));

                if (str_starts_with(strtolower((string) $attribute->nodeName), 'on')
                    || str_contains($value, 'javascript:')
                    || str_starts_with($value, 'data:text/html')) {
                    return "SVG 에 쓸 수 없는 속성: {$attribute->nodeName}";
                }
            }
        }

        return null;
    }
}
