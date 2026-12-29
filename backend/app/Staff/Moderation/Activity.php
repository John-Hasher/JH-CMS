<?php
declare(strict_types=1);
namespace JH\Staff\Moderation;
use JH\Http;
use JH\Common\Time;
use JH\Language;
use JH\Misc\Misc;

class Activity extends Moderation
{
    public function __construct()
    {
        parent::__construct();
    }
    /**
     * Appends a new edit record to an existing log array and returns a JSON string.
     *
     * @param string $logMessage The text content of the edit/log entry.
     * @param string|null $existingLog Existing log payload (JSON string or empty/'0').
     * @param int|null $userId User ID initiating the change (defaults to session ID).
     * @return string Updated JSON string payload for database storage.
     */
    public function updateLog(string $logMessage, ?string $existingLog = null, ?int $userId = null): string
    {
        $userId = $userId ?? (Http::getSession('CURUSER')['id'] ?? 0);

        $newEntry = [
            'u' => $userId,
            'l' => $logMessage,
            't' => Time::datetimeNow()
        ];

        $history = [];
        if (!empty($existingLog) &&$existingLog !== '0') {
            $decoded = json_decode($existingLog, true);
            if (\is_array($decoded)) {
                $history =$decoded;
            }
        }

        $history[] =$newEntry;

        return json_encode($history);
    }

    /**
     * Retrieves and renders the HTML history log for a specific record.
     *
     * @param int $recordId Record primary key ID.
     * @param string $tableName Database table name.
     * @return string Rendered HTML output.
     */
    public function renderPostLog(int $recordId, string$tableName): string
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
