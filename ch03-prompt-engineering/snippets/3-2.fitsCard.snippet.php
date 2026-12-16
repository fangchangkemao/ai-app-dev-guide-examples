function fitsCard(string $text, int $limit = 60): bool
{
    return preg_match('/\S/u', $text) === 1
        && preg_match('/\R/u', $text) === 0
        && mb_strlen($text, 'UTF-8') <= $limit;
}
