<?php
use JH\Theme\Template as T;
if (!\JH\Common\Config::featureEnabled('torrents_enabled')) {
    return;
}
if (!$config["MEMBERSONLY"] || $_SERVER['CURUSER']) {
T::beginBlock($lang->trans('browse',[],'common'));
    $catsquery = $DB->run("SELECT name,id FROM categories WHERE parent_id='0' ORDER BY sort_index ASC");
    echo "<div id='maincats' class='bMenu'><ul>\n";
    while($catsrow = $catsquery->fetch(PDO::FETCH_ASSOC)){
        $name = str_replace(' ', '', strtolower($catsrow['name']));
        echo "<li><a href=\"/category/{$name}/\">".$catsrow["name"]."</a></li>\n";
    }
    echo "</ul></div>\n";

T::endBlock();
}
