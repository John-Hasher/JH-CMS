<?php
declare(strict_types=1);
namespace JH\Blog;
use JH\Common\Config;
use JH\Init\Init;
use JH\DB\Dbexec;
use JH\Blog\View;
use JH\Misc\Misc;
use JH\Security\InputValidator as V;
use JH\Common\Time;
use JH\Http;
use JH\Language;
use JH\Search\ContentSearch;

class Control
{

public int $minchar_title = 5;
public int $minchar_body = 100;
public int $maxchar_body = 10000;
public array $errormessages;
public string $error;
public bool $status = false;
private array $user;
private int $id;
public function __construct()
{
    $lang = Language::service();
    $this->errormessages = [$lang->trans('min.title',[],'blog'),$lang->trans('min.body',[],'blog')];
    $this->user = Http::getSession('CURUSER') ?? [];
}
/**
 * addPost method will add new blog post to db
 * @param array $data array should be in ['title'=>"title",'body'=>"body",'news'=>'yes/no','comments'=>'yes/no']
 * @return bool - true for success, false for error (check method errorMessages to view error message)
 */
public function addPost(array $data):bool
{
    $ck_title = V::checkString($data['title'],$this->minchar_title,100,TRUE);
    $ck_body = V::checkString($data['body'],$this->minchar_body,$this->maxchar_body, FALSE);
    $news = ($data['news'])?"yes":"no";
    $comments = ($data['comments'])?"yes":"no";
    if($ck_title && $ck_body){
        $do = new Dbexec()->run("INSERT INTO blog (title,body,pby,status,pon,comments,news) VALUES (?,?,?,?,?,?,?)",[$data['title'],$data['body'],$this->user['id'],"publish",Time::datetimeNow(),$comments,$news],'ID');
            if(isset($do)){
                $this->status = true;
                $this->id = $do;
                Init::cache()->reset('home_latest_news');
                ContentSearch::syncSafe(static fn(ContentSearch $cs) => $cs->syncBlog((int) $do));
                try {
                    \JH\User\UserStats::increment((int) $this->user['id'], 'blog_posts');
                } catch (\Throwable $e) {
                    (new \JH\Log())->error('reputation', 'Blog post tracking failed', ['id' => $do, 'error' => $e->getMessage()]);
                }
                try {
                    $slug = Misc::titleUrl((string) $data['title']);
                    (new \JH\User\FollowService())->notifyFollowers(
                        (int) ($this->user['id'] ?? 0),
                        (string) ($this->user['username'] ?? 'Someone'),
                        'blog',
                        (string) $data['title'],
                        "/blog/{$slug}-b{$do}.html"
                    );
                } catch (\Throwable) {
                }
                return true;
            }else{
                return false;
            }
    }else{
        if(!$ck_title){ $this->error = $this->errormessages[0]; }
        if(!$ck_body){ $this->error = $this->errormessages[1]; }
        return false;
    }

}
public function lastId(): int
{
    return $this->id ?? 0;
}

/**
 * redirect for new post with new new post id
 * @return string|null
 */
public function redirect():?string
{
    if($this->status){
        $blog = new View($this->id);
        $title = Misc::titleUrl($blog->title());
        $r = "/blog/{$title}-b{$this->id}.html";
    }else{
        $r = null;
    }
    return $r;
}
/**
 * editPost method will update edited post
 * @param array $data should be in ['id'=>'POST_ID','title'=>"title",'body'=>"body",'news'=>'yes/no','comments'=>'yes/no']
 * @return bool -  true for success, false for error (check method errorMessages to view error message)
 */
public function editPost(array $data):bool
{
    $this->id = $data['id'];
    $blog = new View($this->id);
    if($blog->status()===false){
        $this->error = lang()->trans('post.not.found', [], 'blog');
        return false;
    }else{
        $ck_title = V::checkString($data['title'],$this->minchar_title,100,TRUE);
        $ck_body = V::checkString($data['body'],$this->minchar_body,$this->maxchar_body, FALSE);
        if($ck_title && $ck_body){
        $cmd = "";
        $ext = [];
        $do = false;
        $allowedCols = ['title', 'body', 'status', 'comments', 'news'];
        foreach($data as $col => $sel){
            if (!\in_array($col, $allowedCols, true)) {
                continue;
            }
            $add = false;
            if($col == "title"){
                $title = Misc::matchString($blog->title(),$sel);
                $add = ($title===false)?true:false;
            }elseif($col == "body"){
                $body = Misc::matchString($blog->body(false),$sel);
                $add = ($body===false)?true:false;
            }else{
                $add = true;
            }
            if($add){
                $cmd .= "`{$col}`=?,";
                $ext[] = $sel;
            }
        }
        if(!empty($ext)){
            $com = [$this->user['id'],Time::datetimeNow(),$this->id];
            $extx = array_merge($ext,$com);
            $do = new Dbexec()->run("UPDATE blog SET $cmd editby=?,editon=? WHERE id=?",$extx,"STATUS");
            if($do){
                 Init::cache()->reset("blog_{$this->id}");
                 Init::cache()->reset('home_latest_news');
                 ContentSearch::syncSafe(fn(ContentSearch $cs) => $cs->syncBlog((int) $this->id));
            }
        }
        return (bool)$do;
        }else{
            if(!$ck_title){ $this->error = $this->errormessages[0]; }
            if(!$ck_body){ $this->error = $this->errormessages[1]; }
        return false;
        }
    }
}
/**
 * deletePost for removing blog post from public index but will remain in db for reference(only admin/personnel with blog edit clearence can view the deleted post)
 * @param int $id
 * @return bool
 */
public function deletePost(int $id):bool
{
    $do = new Dbexec()->run("UPDATE blog SET del=?,remby=?,remon=? WHERE id=?",["yes",$this->user['id'],Time::datetimeNow(),$id],"STATUS");
    if ($do) {
        Init::cache()->reset("blog_{$id}");
        Init::cache()->reset('home_latest_news');
        ContentSearch::syncSafe(static fn(ContentSearch $cs) => $cs->delete(ContentSearch::TYPE_BLOG, $id));
    }
    return ($do)?true:false;
}
/**
 * errorMessages for viewing error messages on other method
 * @return string
 */
public function errorMessages():string
{
    return $this->error;
}

}
