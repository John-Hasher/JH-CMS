<?php
use JH\Common\Config;
use JH\Torrent\View;
use JH\Http;
use JH\Misc\Misc;
use JH\Security\InputValidator;
$siteConfig = Config::siteConfig();
if (!Config::featureEnabled('torrent_downloads_enabled')) {
    Misc::showError();
}
$downloaderId = (int) (Http::getSession('CURUSER')['id'] ?? 0);
if (!empty($siteConfig['MEMBERSONLY']) && $downloaderId <= 0) {
    Misc::showError();
}
if(permission('torrents.download')){
    $id = Http::attribute('id');
    if (!InputValidator::isValidId($id)){
        Misc::showError();
    }
    $t = new View($id);
    $canEdit = permission('torrents.edit');
    $isVisible = ($t->torrent['visible'] ?? 'yes') === 'yes';
    $isBanned = ($t->torrent['banned'] ?? 'no') === 'yes';
    if ($t->status && ($canEdit || (!$t->deleted() && $isVisible && !$isBanned))) {
        try {
            JH\User\UserStats::increment($downloaderId, 'torrent_downloads');
            (new JH\Torrent\Engagement())->recordDownload((int) $id, $downloaderId);
        } catch (\Throwable $e) {
            (new JH\Log())->error('torrent', 'Download counter failed', ['id' => $id, 'error' => $e->getMessage()]);
        }
        $t->downloadFile();
    }else{
        Misc::showError();
    }
}else{
    Misc::showError();
}
