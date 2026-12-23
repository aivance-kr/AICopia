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
 * 금지 목록 방식이라 악의적인 코드를 완전히 막는 샌드박스는 아니다.
 * 테마 뷰는 서버에서 실행되므로 믿을 수 있는 테마만 올려야 한다.
 */
final class ThemeContentInspector
{
    public const MAX_ENTRIES     = 500;
    public const MAX_ENTRY_BYTES = 5 * 1024 * 1024;
    public const MAX_TOTAL_BYTES = 30 * 1024 * 1024;

    /**
     * 테마 뷰에서 부를 수 없는 함수(소문자)
     */
    private const DENIED_FUNCTIONS = [
        // 명령·코드 실행
        'exec', 'shell_exec', 'system', 'passthru', 'popen', 'proc_open', 'pcntl_exec', 'pcntl_fork',
        'assert', 'create_function', 'dl', 'mail', 'command',
        // 간접 호출
        'call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array',
        'func_overload', 'register_shutdown_function', 'register_tick_function', 'spl_autoload_register',
        'set_error_handler', 'set_exception_handler', 'extract', 'parse_str',
        'filter_var', 'filter_var_array', 'filter_input', 'filter_input_array', 'preg_replace_callback_array',
        'mb_ereg_replace_callback', 'iterator_apply', 'header_register_callback', 'session_set_save_handler',
        'array_udiff', 'array_udiff_assoc', 'array_udiff_uassoc', 'array_diff_ukey', 'array_diff_uassoc',
        'array_uintersect', 'array_uintersect_assoc', 'array_uintersect_uassoc', 'array_intersect_ukey',
        'array_intersect_uassoc',
        // 파일 읽기·쓰기
        'file_get_contents', 'file_put_contents', 'file', 'fopen', 'readfile', 'fpassthru', 'tmpfile',
        'tempnam', 'copy', 'rename', 'unlink', 'mkdir', 'rmdir', 'chmod', 'chown', 'chgrp', 'touch',
        'symlink', 'link', 'readlink', 'glob', 'scandir', 'opendir', 'dir', 'move_uploaded_file',
        'highlight_file', 'show_source', 'php_strip_whitespace', 'parse_ini_file', 'simplexml_load_file',
        'error_log', 'imagepng', 'imagejpeg', 'imagegif', 'imagewebp', 'write_file', 'delete_files', 'directory_map', 'directory_mirror', 'get_filenames',
        // 네트워크
        'curl_init', 'curl_exec', 'curl_multi_exec', 'fsockopen', 'pfsockopen', 'stream_socket_client',
        'stream_socket_server', 'stream_context_create', 'socket_create', 'ftp_connect',
        // 난독화 해제
        'base64_decode', 'gzinflate', 'gzuncompress', 'gzdecode', 'str_rot13', 'convert_uudecode',
        'hex2bin', 'unserialize',
        // 서버 설정·비밀 값
        'phpinfo', 'getenv', 'putenv', 'env', 'ini_set', 'ini_get_all', 'ini_alter', 'set_include_path',
        'get_defined_vars', 'get_defined_constants', 'db_connect',
    ];

    /**
     * 테마 뷰에서 쓸 수 없는 클래스(소문자). `reflection` 으로 시작하는 이름도 막는다.
     */
    private const DENIED_CLASSES = [
        'pdo', 'mysqli', 'sqlite3', 'ffi', 'phar', 'phardata', 'ziparchive', 'soapclient', 'closure',
        'splfileobject', 'spltempfileobject', 'directoryiterator', 'filesystemiterator',
        'recursivedirectoryiterator', 'globiterator', 'arrayobject', 'arrayiterator', 'callbackfilteriterator',
        'simplexmlelement', 'domdocument', 'xmlreader', 'xmlwriter', 'config\database',
    ];

    /**
     * 콜백을 받는 함수(소문자)와 콜백 인자의 순서. 콜백은 내용을 확인할 수 있는 형태만 허용한다.
     */
    private const CALLBACK_FUNCTIONS = [
        'array_map'             => 0,
        'ob_start'              => 0,
        'array_filter'          => 1,
        'array_reduce'          => 1,
        'array_walk'            => 1,
        'array_walk_recursive'  => 1,
        'usort'                 => 1,
        'uasort'                => 1,
        'uksort'                => 1,
        'preg_replace_callback' => 1,
        'array_find'            => 1,
        'array_find_key'        => 1,
        'array_any'             => 1,
        'array_all'             => 1,
    ];

    private const DENIED_VARIABLES = ['$GLOBALS', '$_ENV', '$_SERVER'];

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

    private const TEXT_EXTENSIONS = ['css', 'js', 'json', 'map', 'svg'];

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

        foreach ($tokens as $i => $token) {
            $reason = $this->inspectConstruct($tokens, $i)
                ?? $this->inspectCall($tokens, $i, $closures)
                ?? $this->inspectClass($tokens, $i);

            if ($reason !== null) {
                return "{$token->line}행 {$reason}";
            }
        }

        return null;
    }

    /**
     * 함수 호출이 아닌 금지 문법을 찾는다.
     *
     * @param list<PhpToken> $tokens
     */
    private function inspectConstruct(array $tokens, int $i): ?string
    {
        $token = $tokens[$i];
        $next  = $tokens[$i + 1] ?? null;

        return match (true) {
            $token->is([T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_HALT_COMPILER]) => "사용할 수 없는 구문: {$token->text}",
            $token->text === '`' => '사용할 수 없는 구문: 백틱 명령 실행',
            $token->text === '$', $token->is(T_DOLLAR_OPEN_CURLY_BRACES) => '사용할 수 없는 구문: 가변 변수',
            $token->is(T_VARIABLE) && in_array($token->text, self::DENIED_VARIABLES, true)              => "사용할 수 없는 변수: {$token->text}",
            $token->is(T_USE) && $next !== null && $next->is(T_FUNCTION)                                => '사용할 수 없는 구문: use function',
            $token->is(T_INLINE_HTML) && preg_match('/<\?(?!xml\b)/i', $token->text) === 1              => '짧은 여는 태그(<?)는 <?php 로 바꿔야 합니다.',
            $token->is(T_NAME_RELATIVE)                                                                 => '사용할 수 없는 구문: namespace\\ 이름',
            $token->text === '|>'                                                                       => '사용할 수 없는 구문: 파이프 연산자(|>)',
            $token->is(T_VARIABLE) && $next !== null && $next->is(T_DOUBLE_COLON)                       => '이름을 확인할 수 없는 클래스는 쓸 수 없습니다.',
            default                                                                                     => null,
        };
    }

    /**
     * 금지 함수 호출과, 이름을 알 수 없는 동적 호출을 찾는다.
     *
     * @param list<PhpToken>      $tokens
     * @param array<string, bool> $closures
     */
    private function inspectCall(array $tokens, int $i, array $closures): ?string
    {
        // 문자열 안의 괄호("$name(")는 호출이 아니므로 글자가 아니라 토큰 종류로 본다
        if (! $this->isCharacter($tokens[$i + 1] ?? null, '(')) {
            return null;
        }

        $token    = $tokens[$i];
        $previous = $tokens[$i - 1] ?? null;

        if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_VARIABLE]) || in_array($token->text, [')', ']', '}', '"'], true)) {
            $isClosure = $token->is(T_VARIABLE)
                && ($closures[$token->text] ?? false)
                && ! ($previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) ?? false);

            return $isClosure || $this->isControlParenthesis($tokens, $i)
                ? null
                : '이름을 확인할 수 없는 동적 호출은 쓸 수 없습니다. 전달받은 클로저는 $변수->__invoke(...) 로 호출하세요.';
        }

        if (! $token->is([T_STRING, T_NAME_FULLY_QUALIFIED])
            || ($previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW]) ?? false)) {
            return null;
        }

        $name = $this->normalize($token->text);
        if (in_array($name, self::DENIED_FUNCTIONS, true)) {
            return "사용할 수 없는 함수: {$name}()";
        }

        return isset(self::CALLBACK_FUNCTIONS[$name])
            ? $this->inspectCallback($tokens, $i + 1, self::CALLBACK_FUNCTIONS[$name], $closures)
            : null;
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
            if ($argument[0]->is(T_ELLIPSIS) || (isset($argument[1]) && $argument[0]->is(T_STRING) && $this->isCharacter($argument[1], ':'))) {
                return '콜백을 받는 함수에는 펼침(...)이나 이름 붙인 인자를 쓸 수 없습니다.';
            }
        }

        $callback = $arguments[$position] ?? null;
        if ($callback === null) {
            return null;
        }

        $first = $callback[0];
        $count = count($callback);

        if ($first->is([T_FN, T_FUNCTION]) || ($first->is(T_STATIC) && $count > 1 && $callback[1]->is([T_FN, T_FUNCTION]))) {
            return null;
        }

        // 이름(...) — 이름 자체는 inspectCall·inspectClass 가 따로 검사한다
        if ($count > 3 && $callback[$count - 2]->is(T_ELLIPSIS)
            && $this->isCharacter($callback[$count - 3], '(') && $this->isCharacter($callback[$count - 1], ')')) {
            return null;
        }

        if ($count === 1) {
            if (strtolower($first->text) === 'null' || ($first->is(T_VARIABLE) && ($closures[$first->text] ?? false))) {
                return null;
            }

            if ($first->is(T_CONSTANT_ENCAPSED_STRING)) {
                $name = strtolower(substr($first->text, 1, -1));

                // 이스케이프·클래스::메서드 표기는 받지 않는다
                if (preg_match('/^[a-z_][a-z0-9_]*$/', $name) === 1 && ! in_array($name, self::DENIED_FUNCTIONS, true)
                    && ! isset(self::CALLBACK_FUNCTIONS[$name])) {
                    return null;
                }

                return "콜백으로 사용할 수 없는 함수: {$name}";
            }
        }

        return '콜백은 클로저나 허용된 함수 이름만 쓸 수 있습니다.';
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

            if ($this->isCharacter($token, '(') || $this->isCharacter($token, '[') || $this->isCharacter($token, '{')
                || $token->is([T_CURLY_OPEN, T_ATTRIBUTE])) {
                $depth++;
            } elseif ($this->isCharacter($token, ')') || $this->isCharacter($token, ']') || $this->isCharacter($token, '}')) {
                $depth--;
            }

            $current[] = $token;
        }

        return $arguments;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function inspectClass(array $tokens, int $i): ?string
    {
        $token    = $tokens[$i];
        $previous = $tokens[$i - 1] ?? null;
        $next     = $tokens[$i + 1] ?? null;

        if ($token->is(T_NEW) && $next !== null && ($next->is(T_VARIABLE) || $next->text === '(')) {
            return '이름을 확인할 수 없는 클래스 생성은 쓸 수 없습니다.';
        }
        if (! $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
            return null;
        }

        $isClassName = ($previous?->is([T_NEW, T_USE, T_EXTENDS]) ?? false) || ($next?->is(T_DOUBLE_COLON) ?? false);
        $name        = $this->normalize($token->text);

        return $isClassName && (in_array($name, self::DENIED_CLASSES, true) || str_starts_with($name, 'reflection'))
            ? "사용할 수 없는 클래스: {$token->text}"
            : null;
    }

    /**
     * 같은 파일에서 항상 클로저인 변수 목록.
     *
     * 클로저 대입·호출·메서드 호출·`use (...)`·콜백 인자로만 쓰인 변수만 true 다. 매개변수, foreach, 구조 분해,
     * 참조처럼 다른 값이 들어올 수 있는 자리에 한 번이라도 나오면 false.
     *
     * @param list<PhpToken> $tokens
     *
     * @return array<string, bool>
     */
    private function closureVariables(array $tokens): array
    {
        $safePositions = $this->readOnlyPositions($tokens);
        $closures      = [];
        $assigned      = [];

        foreach ($tokens as $i => $token) {
            if (! $token->is(T_VARIABLE)) {
                continue;
            }

            $isSafe = isset($safePositions[$i])
                || $this->isCharacter($tokens[$i + 1] ?? null, '(')
                || (($tokens[$i + 1] ?? null)?->is(T_OBJECT_OPERATOR) ?? false);

            if (! $isSafe && $this->isCharacter($tokens[$i + 1] ?? null, '=')) {
                $value = $tokens[$i + 2] ?? null;
                if ($value !== null && $value->is(T_STATIC)) {
                    $value = $tokens[$i + 3] ?? null;
                }

                $isSafe = $value !== null && $value->is([T_FN, T_FUNCTION]);
                $assigned[$token->text] = true;
            }

            $closures[$token->text] = $isSafe && ($closures[$token->text] ?? true);
        }

        return array_intersect_key($closures, $assigned);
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
                || ($tokens[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW])) {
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
        if (! $this->isCharacter($tokens[$close], ')')) {
            return false;
        }

        $depth = 0;

        for ($i = $close; $i >= 0; $i--) {
            $depth += match ($tokens[$i]->id) {
                ord(')') => 1,
                ord('(') => -1,
                default  => 0,
            };

            if ($depth === 0) {
                return isset($tokens[$i - 1]) && $tokens[$i - 1]->is([T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH]);
            }
        }

        return false;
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

        if (stripos($content, '<?php') !== false || ($isText && str_contains($content, '<?='))) {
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
        if (stripos($content, '<!DOCTYPE') !== false || stripos($content, '<!ENTITY') !== false) {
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
