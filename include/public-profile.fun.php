<?php
declare(strict_types=1);

/** The legacy account generator copied the login name into the nickname. */
function sh_public_nickname_sql(string $alias = ''): string
{
    if ($alias !== '' && !preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/D', $alias)) {
        throw new InvalidArgumentException('Invalid member table alias');
    }
    $prefix = $alias === '' ? '' : $alias . '.';
    $nickname = "trim({$prefix}nickname)";
    return "case when $nickname in (trim({$prefix}username),trim({$prefix}useremail),trim({$prefix}usermobile))"
        . " then '' else {$prefix}nickname end";
}

function sh_public_nickname($value): string
{
    $name = trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES, 'UTF-8'));
    if ($name === '' || preg_match('/\A(?:\+?86[- ]*)?1(?:[- ]*[0-9]){10}\z/D', $name)
        || filter_var($name, FILTER_VALIDATE_EMAIL) !== false) {
        return '书友';
    }
    return $name;
}

/** Decode the shared legacy/App review column to plain text, not safe HTML. */
function sh_public_review_text(mixed $value): string
{
    // Remove legacy markup before decoding so App-authored literal '<...>' survives.
    return mb_scrub(trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 'UTF-8');
}
