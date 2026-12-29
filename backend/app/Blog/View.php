<?php
declare(strict_types=1);
namespace JH\Blog;
use JH\Common\Config;
use JH\Init\Init;
use JH\DB\Dbexec;
use JH\Page\ViewFormat;
use JH\User\User;
use JH\Common\Time;
use JH\Http;
use JH\Language;

class View
{

private mixed $db,$cache,$config,$user;
public int $id;
public mixed $data;
public bool $status = false;
private object $lang;

public function __construct(int $id)
{
    $this->db = new Dbexec();
    $this->cache = Init::cache();
    $this->config = Config::siteConfig();
    $this->user = Http::getSession('CURUSER');
    $this->lang = Language::service();
    $this->id = $id;
    $this->load();
}

private function fromCache(string $key):mixed
{
return $this->cache->Get($key);
}

private function addCache(string $key, mixed $data):bool
{
return ($this->cache->Set($key,$data,600))?true:false;
}

private function fromDb(?string $key=null):bool
{
    $data = $this->db->run("SELECT * FROM blog WHERE id=?",[$this->id],"FETCH");
    if(isset($data['id'])){
        if(!empty($key)){
            $add = $this->addCache($key,$data);
           //$log = ($add)?null:ADD TO SITE LOG;
        }
        $this->data = $data;
        return true;
    }else{
        return false;
    }
}

public function status():bool
{
    return $this->status;
}

private function load():void
{
    $key = "blog_{$this->id}";
    if($this->cache->isCached()){
        $data = $this->fromCache($key);
        if($data){
            $this->data = $data;
            $this->status = true;
        }else{
            $this->status = $this->fromDb($key);
        }
    }else{
        $this->status = $this->fromDb();
    }
}

public function isDeleted():bool
{
    return ($this->data['del']=="yes")?true:false;
}
public function isMod():bool
{
    return permission('blog.edit');
}
public function isPublisher():bool
{
    $uid = (int) ($this->user['id'] ?? 0);
    return $uid > 0 && (int) ($this->data['pby'] ?? 0) === $uid;
}

public function publishedId():int
{
    return $this->data['pby'];
}
public function hasControl():bool
{
    return ($this->isPublisher() || $this->isMod())?true:false;
}
public function postStatus():string
{
    return $this->data['status'];
}

public function statusNotify():?string
{
    return ($this->data['status']=="hide")?"<span class=\"badge rounded-pill bg-secondary\"><i class=\"bi bi-eye-slash\"></i>&nbsp;{$this->lang->trans('unpub',[],'blog')}</span>":null;
}

public function siteNews():bool
{
    return ($this->data['news']=="yes")?true:false;
}

public function commentStatus():bool
{
    return ($this->data['comments']=="yes")?true:false;
}

public function userInfo():object
{
    return new User('i',$this->publishedId());
}

public function nagivation(): string
{
    $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

    if ($this->siteNews()) {
        $href  = '/blog/';
        $icon  = 'bi-house-door-fill';
        $label = $this->lang->trans('blog.home', [], 'blog');
        $tip   = $this->lang->trans('backto.news', [], 'blog');
    } else {
        $user  = $this->userInfo()->name();
        $href  = '/user/' . rawurlencode($user) . '/blog/';
        $icon  = 'bi-person-fill';
        $label = $e($user) . $this->lang->trans('his.blog', [], 'blog');
        $tip   = $this->lang->trans('backto.blog', ['%user%' => $e($user)], 'blog');
    }

    return '<nav aria-label="breadcrumb">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item">
                        <a class="breadcrumb-link" href="' . $href . '" title="' . $tip . '">
                           <i class="bi ' . $icon . ' me-1"></i>' . $label.'
                        </a>
                    </li>
                    <li class="breadcrumb-divider"></li>
                    <li class="breadcrumb-item" aria-current="page">
                        <span class="breadcrumb-text text-truncate">' . $this->title() . '</span>
                    </li>
                </ol>
            </nav>';
}

public function title():string
{
    return htmlspecialchars($this->data['title']);
}

public function body(bool $format=true):string
{
    return ($format)?ViewFormat::formatContentCached((string) $this->data['body'], 'blog', 600):$this->data['body'];
}

public function postedOn():string
{
    return Time::timeTag($this->data['pon']);
}

public function views():string
{
    return number_format($this->data['views']);
}

public function postUrl():string
{
    return $this->config['SITEURL']."/blog/".\JH\Misc\Misc::titleUrl($this->title())."-b{$this->id}.html";
}


}
