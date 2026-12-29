<?php
declare(strict_types=1);
namespace JH\Blog;
use JH\Init\Init;
use JH\Common\Config;
use JH\DB\Dbexec;
use JH\User\User;
use JH\Page\Pagination;
use JH\Language;
use JH\Http;

class Blog
{

private mixed $cache,$config,$pagination,$data;
private Dbexec $db;
private readonly mixed $user;
public readonly int $id;
public int $page,$total,$totalpages;
private int $limit,$start;
private array $param;
private int $maxresults=1000;
private int $cache_expiry = 600; //10 minutes
public readonly string $type;
public string $where;
private object $lang;

/**
 * Set type and limit for finding blog list
 * @param string $type USER($ID is must else the page will return 0),NEWS,NEW
 * @param int $id for type USER
 * @param int $limit optional per page (default is from config)
 */
public function __construct(string $type,int|bool $id=false,?int $limit=null)
{
    $this->db = new Dbexec();
    $this->cache = Init::cache();
    $this->config = Config::siteConfig();
    $this->pagination = new Pagination();
    $this->lang = Language::service();
    $this->user = Http::getSession('CURUSER');
    $this->type = $type;
    $this->id = $id ? (int) $id : 0;
    $this->limit = (int) (($limit === null || $limit <= 0) ? ($this->config['RESULT_BLOG'] ?? 10) : $limit);
    $this->prepare();
}

private function fromDb():bool
{
    if(isset($this->where) && isset($this->start)){
        $this->data = $this->db->run("SELECT id, title, pon, pby, status, del FROM blog WHERE $this->where ORDER BY pon DESC LIMIT $this->start, $this->limit",$this->param);
        return true;
    }else{
        return false;
    }
}

private function prepare():void
{
    if($this->type=="NEWS"){
        $this->where = "news=? AND status=? AND del=?";
        $this->param = ["yes","publish","no"];
    }elseif($this->type=="NEW"){
        $this->where = "news=? AND status=? AND del=? AND pon BETWEEN DATE_SUB((SELECT MAX(pon) FROM blog), INTERVAL 2 DAY)AND (SELECT MAX(pon) FROM blog)";
        $this->param = ["no","publish","no"];
    }elseif($this->type=="USER" && !empty($this->id)){
        if((int) ($this->user['id'] ?? 0) === $this->id || permission('blog.edit')){
            $this->where = "pby=? ".((permission('blog.edit'))?"":"AND del='no'");
            $this->param = [$this->id];
        }else{
            $this->where = "pby=? AND news=? AND status=? AND del=?";
            $this->param = [$this->id,"no","publish","no"];
        }
    }
    if(isset($this->where)){
        $this->total = $this->db->run("SELECT COUNT(*) FROM blog WHERE $this->where LIMIT $this->maxresults",$this->param,"COUNT");
       // $this->total = min($count, $this->maxresults);
    }else{
        $this->total = 0;
    }
}

public function getTotal():int
{
    return $this->total;
}
public function setPage(int $page):void
{
    if($this->total > 0){
        $this->totalpages = max(1, (int) ceil($this->total / max(1, $this->limit)));
        $this->page = ($page <= 0 || $page > $this->totalpages)?1:$page;
        $this->start = ($this->page - 1) * $this->limit;
    }
}
public function pagination(string $url,?string $ext=null):bool|string
{
    $view = false;
     if(isset($this->page) && ($this->total)){
        if(!empty($ext)){ $this->pagination->setUrlsuffix($ext); }
        $this->pagination->set($this->total,$this->limit,$url,$this->page);
        $view = $this->pagination->view();
     }
     return $view;
}

/**
 * Displays a user's blog posts with their titles and posted dates.
 * @return string
 */
public function viewTable():string
{
    $list = $this->fromDb();
    $out = '<div class="card shadow-sm rounded-9 overflow-hidden mb-3">'
         . '<div class="list-group list-group-flush">';
    $hasPosts = false;
    if($list){
        while($row = $this->data->fetch(\PDO::FETCH_ASSOC)){
            $hasPosts = true;
            $stat = '';
            $del = '';
            if(((int) ($this->user['id'] ?? 0) === (int) $row['pby'] || permission('blog.edit')) && $row['status']=="hide"){
                $hidden = htmlspecialchars($this->lang->trans('unpub', [], 'blog'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $stat = '<span class="badge theme-secondary rounded-pill">' . $hidden . '</span>';
            }
            if(permission('blog.edit') && $row['del']=="yes"){
                $deleted = htmlspecialchars($this->lang->trans('del.post', [], 'blog'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $del = '<span class="badge theme-danger rounded-pill">' . $deleted . '</span>';
            }
            $out .= self::renderPostItem($row, $stat . $del, false);
        }
    }
    if (!$hasPosts) {
        $out .= '<div class="list-group-item text-center fg-secondary py-5"><i class="bi bi-inbox fs-2 d-block mb-2" aria-hidden="true"></i>'
              . htmlspecialchars($this->lang->trans('no.post', [], 'blog'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>';
    }
    return $out . '</div></div>';
}

/**
 * Will provide an output for blog site news post listing
 * @return string
 */
public function viewNews(): string
{
    $list  = $this->fromDb();
    $title = $this->lang->trans('news', [], 'blog');

    $out = '<div class="card shadow-sm rounded-9 overflow-hidden mb-3">'
         . '<div class="card-body bg-1 border-bottom p-3 sm:p-4">'
         . '<h2 class="h5 m-0 fw-bold"><i class="bi bi-newspaper fg-primary me-2" aria-hidden="true"></i>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</h2>'
         . '</div>';

    $hasPosts = false;
    if ($list) {
        $uid      = (int) ($this->user['id'] ?? 0);
        $canEdit  = permission('blog.edit');
        $hiddenTx = htmlspecialchars($this->lang->trans('unpub', [], 'blog'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $out .= '<div class="list-group list-group-flush">';

        while ($row = $this->data->fetch(\PDO::FETCH_ASSOC)) {
            $hasPosts = true;
            // Unpublished badge, only for the author or editors
            $badge = '';
            if (($uid == $row['pby'] || $canEdit) && $row['status'] === 'hide') {
                $badge = '<span class="badge theme-secondary rounded-pill">' . $hiddenTx . '</span>';
            }

            $out .= self::renderPostItem($row, $badge, true);
        }

        $out .= '</div>';
    }
    if (!$hasPosts) {
        $out .= '<div class="card-body text-center fg-secondary py-5">'
              .   '<i class="bi bi-inbox fs-2 d-block mb-2" aria-hidden="true"></i>'
              .   htmlspecialchars($this->lang->trans('no.news', [], 'blog'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
              . '</div>';
    }

    return $out . '</div>';
}

private static function renderPostItem(array $row, string $badges, bool $linkRow): string
{
    $url = '/blog/' . \JH\Misc\Misc::titleUrl($row['title']) . '-b' . (int) $row['id'] . '.html';
    $url = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $title = htmlspecialchars($row['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $icon = $linkRow ? 'bi-newspaper' : 'bi-journal-text';
    $out = $linkRow
        ? '<a href="' . $url . '" class="list-group-item list-group-item-action p-3 sm:p-4">'
        : '<div class="list-group-item p-3 sm:p-4">';
    $out .= '<div class="d-flex flex-wrap justify-content-between align-items-center gap-3">'
          . '<div class="d-flex align-items-start gap-3" style="min-width: 0;">'
          . '<span class="bg-subtle-primary fg-primary rounded-5 p-2 flex-shrink-0"><i class="bi ' . $icon . ' fs-5" aria-hidden="true"></i></span>'
          . '<div class="text-break" style="min-width: 0;">'
          . ($linkRow ? '<span class="fw-semibold">' . $title . '</span>' : '<a class="fw-semibold text-decoration-none" href="' . $url . '">' . $title . '</a>');
    if ($badges !== '') {
        $out .= '<div class="d-flex flex-wrap gap-2 mt-1">' . $badges . '</div>';
    }
    return $out . '</div></div>'
         . '<div class="small fg-secondary"><i class="bi bi-clock me-1" aria-hidden="true"></i>' . \JH\Common\Time::timeTag($row['pon']) . '</div>'
         . '</div>' . ($linkRow ? '</a>' : '</div>');
}

}
