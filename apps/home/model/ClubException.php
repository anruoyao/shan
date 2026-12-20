<?php
declare(strict_types=1);

namespace app\home\model;

use RuntimeException;

/** A message safe to present to the requester, with its HTTP status as the code. */
final class ClubException extends RuntimeException
{
}
