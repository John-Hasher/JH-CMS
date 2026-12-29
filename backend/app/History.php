<?php
declare(strict_types=1);
namespace JH;
use JH\Http;
use JH\Common\Time;
use JH\Language;
use JH\Staff\Moderation\Moderation;
use JH\Misc\Misc;
class History extends Moderation
{

public array $history;
public string $newLines;
public function __construct()
{
    parent::__construct();
}

public function newLine(string $new):void
{
    if(!empty($this->newLines)){
        $this->newLines .= "{$new}\n";
    }else{
        $this->newLines = "{$new}\n";
    }
}
/**
 * Adds new changes to the excisting history of the post and returns the formatted string to save on DB.
 * @return string new history formatted for saving on DB
 */
public function fullHistory(string $oldHistory):string
{
    if ($oldHistory === '0' || $oldHistory === '') {
        $this->history = [];
    } else {
        $this->history = Misc::decodeStructured($oldHistory) ?? [];
    }
    if(empty($this->newLines)){
         return '0';
    }
    $new = [
        'u' => Http::getSession('CURUSER')['id']??0,
        'l' => $this->newLines,
        't' => Time::datetimeNow()
    ];
    array_push($this->history,$new);
    return json_encode($this->history);
}

    /**
     * Retrieves and renders the HTML history log for a specific record.
     *
     * @param int $recordId Record primary key ID.
     * @param string $tableName Database table name.
     * @return string Rendered HTML output.
     */
    public function renderHistory(int $recordId, string$tableName): string
    {
        if (!\in_array($tableName,self::ALLOWED_TABLES, true)) {
            //throw new \InvalidArgumentException("Unauthorized or invalid table specified: {$tableName}");
            return '';
        }

        $column = 'history';
        $query = "SELECT `{$column}` FROM `{$tableName}` WHERE id = ?";
        $result = $this->db->run($query, [$recordId], "FETCH");

        if (empty($result[$column])) {
            return '<div class="small ps-2 mb-1">' . Language::service()->trans('history.empty', [], 'staff') . '</div>';
        }

        $historyData = Misc::decodeStructured((string) $result[$column]);
        if ($historyData === null) {
            return '<div class="small ps-2 mb-1">' . Language::service()->trans('history.invalid', [], 'staff') . '</div>';
        }
        if ($historyData === []) {
            return '<div class="small ps-2 mb-1">' . Language::service()->trans('history.empty', [], 'staff') . '</div>';
        }

        krsort($historyData);
        \JH\User\User::preload(array_column($historyData, 'u'));

        $html = '<div class="alert alert-primary" role="alert" title="' . htmlspecialchars(Language::service()->trans('history.title', [], 'staff'), ENT_QUOTES, 'UTF-8') . '">';
        foreach ($historyData as $entry) {
            $user = new \JH\User\User('id',$entry['u']);
            $logContent = nl2br(htmlspecialchars($entry['l'], ENT_QUOTES, 'UTF-8'));
            $html .= '<span class="mb-1"><div class="fw-semibold">' . $logContent .
                     '<p class="small fw-normal ps-1">' . Language::service()->trans('edited.by', [], 'staff') . ' ' . $user->online(true) .
                     $user->link().', '.
                     Time::timeTag($entry['t']) . '</p></div></span><hr>';
        }
        $html .= '</div>';

        return $html;
    }


}
