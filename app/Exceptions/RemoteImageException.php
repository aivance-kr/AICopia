<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** 외부 이미지를 가져올 수 없을 때. 메시지는 관리자 화면에 그대로 표시한다. */
class RemoteImageException extends RuntimeException
{
}
