<?php
use JH\Theme\Template as T;

T::beginBlock('Powered By');
echo '<div class="small fg-2 text-center">Powered by <strong>' . htmlspecialchars((string) ($config['SITENAME'] ?? 'JH CMS'), ENT_QUOTES, 'UTF-8') . '</strong> &middot; PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '</div>';
T::endBlock();
