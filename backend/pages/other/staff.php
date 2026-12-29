<?php
use JH\Http;
// Public staff listing: one column per public role with its members.
use JH\DB\Dbexec;
use JH\Page\StaffTeam;
use JH\Theme\View;

$db = new Dbexec();
try {
    $columns = StaffTeam::columns($db);
} catch (Throwable) {
    $columns = [];
}

Http::response(View::render('other/staff.latte', [
    'title'   => lang()->trans('staff.team', [], 'common'),
    'icon'    => 'people-fill',
    'columns' => $columns,
]));
