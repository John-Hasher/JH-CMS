<?php
declare(strict_types=1);

namespace JH\Page;

class Pagination
{
    private int $currentPage = 1;
    private int $totalRecords = 0;
    private int $limit = 25;
    private string $baseUrl = '';
    private int $maxButtons = 7;
    private string $suffix = '';
    private bool $hasSuffix = false;
    private bool $pageOneAsSegment = false;
    private static bool $scriptRegistered = false;

    public function set(int $total, int $limit, ?string $url = null, ?int $page = null): void
    {
        $this->totalRecords = max(0, $total);
        $this->limit        = max(1, $limit);

        if (!empty($url)) {
            $this->baseUrl = rtrim($url, '/');
        }

        if ($page !== null && $page > 0) {
            $this->currentPage = $page;
        } else {
            $detected = $_GET['pg'] ?? $_GET['page'] ?? 1;
            $this->currentPage = max(1, (int)$detected);
        }
    }

    public function setUrlsuffix(?string $suffix): void
    {
        if (!empty($suffix)) {
            $this->hasSuffix = true;
            $this->suffix = trim($suffix);
        }
    }

    public function setPageOneAsSegment(bool $enabled): void
    {
        $this->pageOneAsSegment = $enabled;
    }

    public function totalPages(): int
    {
        if ($this->totalRecords === 0) {
            return 0;
        }
        return (int)ceil($this->totalRecords / $this->limit);
    }

    private function buildUrl(int $page): string
    {
        $base = rtrim($this->baseUrl, '/');
        $pagePart = ($page === 1 && !$this->pageOneAsSegment) ? '/' : '/' . $page . '/';

        if (!$this->hasSuffix || empty($this->suffix)) {
            return $base . $pagePart;
        }

        $suffix = $this->suffix;

        if (!str_starts_with($suffix, '/') && !str_starts_with($suffix, '?')) {
            $suffix = '?' . ltrim($suffix, '?');
        }

        if (str_starts_with($suffix, '?')) {
            return $base . $pagePart . $suffix;
        } else {
            return $base . ($page > 1 ? '/' . $page : '') . '/' . trim($suffix, '/');
        }
    }

    public function currentURL(): ?string
    {
        if ($this->baseUrl === '') {
            return null;
        }
        return $this->buildUrl($this->currentPage);
    }

    public function view(): string
    {
        if ($this->totalRecords === 0) {
            $detected = $_GET['pg'] ?? $_GET['page'] ?? 1;
            $this->currentPage = max(1, (int)$detected);
        }

        $totalPages = $this->totalPages();
        if ($totalPages <= 1 || $this->currentPage > $totalPages) {
            return '';
        }

        // Register the global jump script via Template engine once per request
        if (!self::$scriptRegistered) {
            self::$scriptRegistered = true;
            \JH\Theme\Template::addFooterScript('
                document.addEventListener("click", function(e) {
                    let btn = e.target.closest(".js-jump-page");
                    if (!btn) return;

                    let baseUrl = btn.dataset.baseUrl;
                    let maxPages = parseInt(btn.dataset.totalPages, 10);
                    let hasSuffix = btn.dataset.hasSuffix === "1";
                    let suffix = btn.dataset.suffix;

                    let input = prompt("Jump to page (1 - " + maxPages + "):");
                    if (input !== null) {
                        let page = parseInt(input, 10);
                        if (!isNaN(page) && page >= 1 && page <= maxPages) {
                            let pagePart = (page === 1) ? "/" : "/" + page + "/";
                            let querySuffix = hasSuffix ? (suffix.startsWith("?") ? suffix : "?" + suffix) : "";
                            window.location.href = baseUrl + pagePart + querySuffix;
                        } else {
                            alert("Please enter a valid page number between 1 and " + maxPages);
                        }
                    }
                });
            ');
        }

        $html = '<nav aria-label="Search results pagination" class="pe-3">
                    <ul class="pagination justify-content-end mb-0 align-items-center">';

        if ($totalPages > 5) {
            $safeBaseUrl = htmlspecialchars($this->baseUrl, ENT_QUOTES, 'UTF-8');
            $safeSuffix = htmlspecialchars($this->suffix, ENT_QUOTES, 'UTF-8');
            $hasSuffixFlag = $this->hasSuffix ? '1' : '0';

            $html .= '<li class="page-item me-1">
                        <button type="button" class="page-link bg-light text-secondary border js-jump-page"
                                title="Jump to page"
                                data-base-url="' . $safeBaseUrl . '"
                                data-total-pages="' . $totalPages . '"
                                data-has-suffix="' . $hasSuffixFlag . '"
                                data-suffix="' . $safeSuffix . '">
                            <i class="bi bi-search"></i>
                        </button>
                      </li>';
        }

        if ($totalPages <= 9) {
            $start = 1;
            $end = $totalPages;
        } else {
            $maxButtons = $this->maxButtons;
            $half       = (int)floor($maxButtons / 2);

            if ($this->currentPage <= $half) {
                $start = 1;
                $end   = $maxButtons;
            } elseif ($this->currentPage >= $totalPages - $half) {
                $start = $totalPages - $maxButtons + 1;
                $end   = $totalPages;
            } else {
                $start = $this->currentPage - $half;
                $end   = $this->currentPage + $half;
            }

            if ($start === 2) {
                $start = 1;
            }
            if ($end === $totalPages - 1) {
                $end = $totalPages;
            }
        }

        if ($totalPages > 9 && $start > 1) {
            $html .= '<li class="page-item"><a class="page-link" href="' . htmlspecialchars($this->buildUrl(1), ENT_QUOTES, 'UTF-8') . '">1</a></li>';
            if ($start > 2) {
                $html .= '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
            }
        }

        for ($i = $start; $i <= $end; $i++) {
            $active = ($i === $this->currentPage) ? ' active' : '';
            $currentAttr = ($i === $this->currentPage) ? ' aria-current="page"' : '';
            $html .= '<li class="page-item' . $active . '"><a class="page-link" href="' . htmlspecialchars($this->buildUrl($i), ENT_QUOTES, 'UTF-8') . '"' . $currentAttr . '>' . $i . '</a></li>';
        }

        if ($totalPages > 9 && $end < $totalPages) {
            $html .= '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
            $html .= '<li class="page-item"><a class="page-link" href="' . htmlspecialchars($this->buildUrl($totalPages), ENT_QUOTES, 'UTF-8') . '">' . $totalPages . '</a></li>';
        }

        $html .= '</ul></nav>';

        return $html;
    }
}
