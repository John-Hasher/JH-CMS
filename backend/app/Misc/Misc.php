<?php
declare(strict_types=1);
namespace JH\Misc;
use JH\DB\Dbexec;
use function lang;
use JH\Init\Init;

final class Misc
{

/**
 * converts post title to seo URL
 * @param string $title
 * @return string
 */
public static function titleUrl(string $title): string
{
    $string = $title
        |> strtolower(...)
        |> (fn($s) => preg_replace('/[^a-z0-9]+/i', '-', $s))
        |> (fn($s) => trim($s, '-'));
    return $string;
}

public static function searchTag(mixed $tag): string
{
    $s = trim((string)$tag);
    $s = preg_replace('/[^a-zA-Z0-9; ]/', '', $s);
    $s = preg_replace('/[; ]*;[; ]*/', ';', $s);
    $s = preg_replace('/ {2,}/', ' ', $s);
    $s = trim($s, '; ');

    $array = explode(';', $s);

    return json_encode(array_values(array_filter($array)));
}



/**
 * Passes only Alphanumeric Characters and only one white spaces
 * @param string $text
 * @return array|string|null
 */
public static function alphanumOnly(string $text):?string
{
    $string = $text
        |> trim(...)
        |> (fn($s) => preg_replace('/[^a-zA-Z0-9 ]/', '', $s))
        |> (fn($s) => preg_replace('/ {2,}/', ' ', $s))
        |> (fn($s) => trim($s, ' '));
    return $string;
}
/**
 * trunicateString will trim the input text if it exceeds the input length
 * @param string $text Text to trim
 * @param int $length Maximum Length Allowed
 * @return string
 */
public static function trunicateString(string $text,int $length):?string
{
    $textlen = \strlen($text);
    if($textlen > $length){
        $half = (int) ceil($length / 2);
        $start = substr($text, 0, $half);
        $end = substr($text, -$half);
        return $start." ... ".$end;
    }
    return $text;
}
/**
 * Summary of isSerialized
 * @param string $data
 * @return bool
 */
public static function isSerialized(mixed $data):mixed
{
    if (!\is_string($data)) {
        return false;
    }
    if (\strlen($data) < 4 || $data[1] !== ':') {
        return false;
    }
    if ($data === 'b:0;') {
        return true;
    }

    try {
        return (@unserialize($data, ['allowed_classes' => false]) !== false);
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * Decode JSON-encoded array data with safe fallback to legacy PHP-serialized arrays.
 */
public static function decodeStructured(?string $raw): ?array
{
    if ($raw === null || $raw === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (\is_array($decoded)) {
        return $decoded;
    }
    if (!self::isSerialized($raw)) {
        return null;
    }
    $unserialized = @unserialize($raw, ['allowed_classes' => false]);
    return \is_array($unserialized) ? $unserialized : null;
}

public static function numberShorten(float|int $number, int $precision = 1):string
{
    if ($number === 0) {
        return '0';
    }

    $units = ['', 'K', 'M', 'B', 'T', 'Qa', 'Qi'];
    $absolute = abs($number);

    $i = (int) floor(log($absolute, 1000));
    $i = min($i, \count($units) - 1);

    if ($i === 0) {
        return (string) $number;
    }

    $value = $number / (1000 ** $i);
    $formatted = number_format($value, $precision, '.', '');

    if (str_contains($formatted, '.')) {
        $formatted = rtrim(rtrim($formatted, '0'), '.');
    }

    return $formatted . $units[$i];
}

/**
 * Saves the clean, current REQUEST_URI to the user's database record.
 * @param int $userId Active user ID.
 * @return string The sanitized current URL saved to the database.
*/
public static function where(int $userId,bool $update=true):string
{
    if (!\JH\Security\InputValidator::isValidId($userId)) {
        return '';
    }
        $rawUri = $_SERVER['REQUEST_URI'] ?? '/';
        $currentUrl = filter_var($rawUri, FILTER_SANITIZE_URL);
        if($update){
            (new Dbexec())->run(
                "UPDATE users SET page = ? WHERE id = ?",
                [$currentUrl, $userId],
                'STATUS'
            );
        }
    return $currentUrl;
}
/**
 * showError() for display errors
 * @param mixed $title
 * @param mixed $message
 * @param bool $notfound true(default) to display the page as not found and false to display only error message
 * @return never
 */
public static function showError(?string $title=null,?string $message=null,bool $notfound=true):never
{
    $message = (isset($message))?htmlspecialchars($message):lang()->trans('error.not.found',domain:'error');
    $title = (isset($title))?htmlspecialchars($title):null;
    if($notfound){
        \JH\Routes\Load::error(404);
    }else{
        \JH\Http::response(\JH\Theme\View::render('error/error.latte', [
            'title'        => $title,
            'message'      => $message,
        ]));
    }
    die();
}
/**
 * Loads the list of countries from the cache or database.
 * @return array|bool|mixed
 */
public static function loadCountryList(): array
{
    $cache = Init::cache();
    // Own key: "countries" is also written by CacheFiles as an unsorted, non id-keyed list
    $key = 'countries_by_name';
    $countries = $cache->isCached() ? $cache->Get($key) : false;
    if (\is_array($countries) && $countries !== []) {
        return $countries;
    }
    $res = (new Dbexec())->run("SELECT id, name, flagpic FROM countries ORDER BY name ASC, id ASC");
    $countries = [];
    if ($res instanceof \PDOStatement) {
        foreach ($res->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $countries[(int) $row['id']] = $row;
        }
    }
    if ($countries !== [] && $cache->isCached()) {
        $cache->Set($key, $countries, 86400);
    }
    return $countries;
}
/**
 * Prints the country select dropdown.
 * @param string $name The name attribute for the select element.
 * @param int|null $selected The ID of the selected country.
 * @return string The HTML for the select element.
 */
public static function printCountry(string $name,?int $selected=null): string
{
    $r = "<select id=\"country\" name=\"" . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "\" placeholder=\"Select Category\" autocomplete=\"off\">\n";
    $r .= "  <option value=\"\">" . lang()->trans('select.country',domain:'account') . "</option>\n";

    foreach (self::loadCountryList() as $list) {
            $cId = (int)$list['id'];
            $cName = htmlspecialchars($list['name'], ENT_QUOTES, 'UTF-8');
            $cIcon = htmlspecialchars($list['flagpic'] ?? 'tag', ENT_QUOTES, 'UTF-8');
            $mySel = ($selected==$cId)?" selected":"";
            $r .= "    <option value=\"{$cId}\" data-icon=\"flag-icon flag-icon-{$cIcon}\" data-parent=\"{$cName}\"{$mySel}>{$cName}</option>\n";
        }

    $r .= "</select>";
    return $r;
}

/**
 * matchString can be used to check if the posted text is same as the old text on db, admin can avoid replacing the same data
 * @param string $old old text from db
 * @param string $new new posted text
 * @return bool - true for match and false for mismatch
 */
public static function matchString(string $old,string $new):bool
{
    return ($old===$new)?true:false;
}

}
