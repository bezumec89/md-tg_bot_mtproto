<?php
/**
 * Telegram MTProto
 *
 * Модуль Telegram для MajorDoMo на базе полного клиентского API Telegram (MTProto)
 * через библиотеку MadelineProto (https://github.com/danog/MadelineProto).
 *
 * Структура, таблицы, команды, события и публичные методы повторяют
 * модуль Anisan/majordomo-telegram (Bot API), поэтому существующие
 * сценарии переносятся почти без изменений.
 *
 * Работает в двух режимах:
 *  - bot  : вход по токену бота от @BotFather, но через MTProto (файлы до 2/4 ГБ, без лимитов Bot API);
 *  - user : вход как обычный аккаунт Telegram (userbot) по номеру телефона, коду и паролю 2FA.
 *
 * Архитектура:
 *  - веб-часть (админка, вызовы из сценариев) НЕ загружает MadelineProto: все отправки
 *    кладутся в очередь tgm_queue;
 *  - цикл scripts/cycle_telegram_mtproto.php держит MTProto-сессию, принимает обновления
 *    (TgmEventHandler) и раз в секунду отправляет очередь. Внутри цикла (код команд и событий)
 *    методы отправки выполняются сразу и возвращают реальный результат.
 *
 * @package project
 * @author  на основе модуля Isupov Andrey <eraser1981@gmail.com>
 */

class telegram_mtproto extends module
{
    /** @var object|null Экземпляр MadelineProto (EventHandler), доступен только внутри цикла */
    public $mtproto = null;

    /** @var array Кэш данных о собственном аккаунте */
    private $me = null;

    private $latest_heartbeat = 0;
    private $latest_cleanup = 0;

    // Типы событий (совместимы с оригинальным модулем + новые)
    const EVENT_TEXT = 1;
    const EVENT_IMAGE = 2;
    const EVENT_VOICE = 3;
    const EVENT_AUDIO = 4;
    const EVENT_VIDEO = 5;
    const EVENT_DOCUMENT = 6;
    const EVENT_STICKER = 7;
    const EVENT_LOCATION = 8;
    const EVENT_CALLBACK = 9;
    const EVENT_POLL_ANSWER = 10;
    const EVENT_EDIT = 11;      // новое: изменение сообщения
    const EVENT_RAW = 12;       // новое: любое MTProto-обновление
    const EVENT_START = 13;     // новое: запуск цикла / подключение

    // Статусы очереди
    const Q_NEW = 0;
    const Q_SENT = 1;
    const Q_ERROR = 2;
    const Q_PROCESSING = 3;

    function __construct()
    {
        $this->name = "telegram_mtproto";
        $this->title = "Telegram MTProto";
        $this->module_category = "<#LANG_SECTION_APPLICATIONS#>";
        $this->checkInstalled();
        $this->getConfig();
        if (!isset($this->id)) $this->id = 0;
    }

    function getConfig()
    {
        parent::getConfig();
        $keys = array(
            'TGM_API_ID', 'TGM_API_HASH', 'TGM_MODE', 'TGM_BOT_TOKEN', 'TGM_PHONE',
            'TGM_SESSION_DIR', 'TGM_STORAGE', 'TGM_COUNT_ROW', 'TGM_PLAYER',
            'TGM_DEBUG', 'TGM_MP_LOG_LEVEL', 'TGM_REG_USER', 'TGM_IGNORE_UNKNOWN', 'TGM_IGNORE_GROUPS',
            'TGM_USEPROXY', 'TGM_PROXY_TYPE', 'TGM_PROXY_URL', 'TGM_PROXY_LOGIN', 'TGM_PROXY_PASSWORD', 'TGM_PROXY_SECRET',
            'TGM_IPRESOLV', 'TGM_HISTORY_ONLY_ERRORS', 'TGM_HISTORY_DAYS', 'TGM_SAVE_UNICODE',
            'TGM_MAX_RETRY', 'TGM_QUEUE_BATCH', 'TGM_TIMEOUT',
        );
        foreach ($keys as $k) {
            if (!isset($this->config[$k])) $this->config[$k] = '';
        }
        if ($this->config['TGM_MODE'] == '') $this->config['TGM_MODE'] = 'bot';
        if ($this->config['TGM_COUNT_ROW'] == '') $this->config['TGM_COUNT_ROW'] = 3;
        if ($this->config['TGM_HISTORY_DAYS'] == '') $this->config['TGM_HISTORY_DAYS'] = 7;
        if ($this->config['TGM_MAX_RETRY'] == '') $this->config['TGM_MAX_RETRY'] = 5;
        if ($this->config['TGM_QUEUE_BATCH'] == '') $this->config['TGM_QUEUE_BATCH'] = 20;
        if ($this->config['TGM_TIMEOUT'] == '') $this->config['TGM_TIMEOUT'] = 30;
    }

    function saveParams($data = 0)
    {
        $p = array();
        if (isset($this->id)) $p["id"] = $this->id;
        if (isset($this->view_mode)) $p["view_mode"] = $this->view_mode;
        if (isset($this->edit_mode)) $p["edit_mode"] = $this->edit_mode;
        if (isset($this->tab)) $p["tab"] = $this->tab;
        return parent::saveParams($p);
    }

    function getParams()
    {
        global $id, $mode, $view_mode, $edit_mode, $tab;
        if (isset($id)) $this->id = $id;
        if (isset($mode)) $this->mode = $mode;
        if (isset($view_mode)) $this->view_mode = $view_mode;
        if (isset($edit_mode)) $this->edit_mode = $edit_mode;
        if (isset($tab)) $this->tab = $tab;
    }

    function run()
    {
        $out = array();
        if ($this->action == 'admin') {
            $this->admin($out);
        } else {
            $this->usual($out);
        }
        if (isset($this->owner->action)) $out['PARENT_ACTION'] = $this->owner->action;
        if (isset($this->owner->name)) $out['PARENT_NAME'] = $this->owner->name;
        $out['VIEW_MODE'] = $this->view_mode;
        $out['EDIT_MODE'] = $this->edit_mode;
        $out['MODE'] = $this->mode;
        $out['ACTION'] = $this->action;
        $out['DATA_SOURCE'] = $this->data_source;
        $out['TAB'] = $this->tab;
        if ($this->single_rec) $out['SINGLE_REC'] = 1;
        $this->data = $out;
        $p = new parser(DIR_TEMPLATES . $this->name . "/" . $this->name . ".html", $this->data, $this);
        $this->result = $p->result;
    }

    // ------------------------------------------------------------------
    // Логирование
    // ------------------------------------------------------------------
    function info($content)
    {
        if ($this->config['TGM_DEBUG'] != 2) $this->log($content);
    }

    function debug($content)
    {
        if ($this->config['TGM_DEBUG'] == 1) $this->log($content);
    }

    function warning($content)
    {
        $this->log($content);
    }

    function log($message)
    {
        if (is_array($message) || is_object($message)) {
            $message = json_encode($this->toPlain($message), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        DebMes($message, "telegram_mtproto");
    }

    /**
     * Приводит ответ MTProto (бинарные поля, объекты) к виду, пригодному для json_encode.
     */
    function toPlain($data, $depth = 0)
    {
        if ($depth > 12) return null;
        if (is_object($data)) {
            if (method_exists($data, 'jsonSerialize')) {
                $data = $data->jsonSerialize();
            } else {
                $data = get_object_vars($data);
            }
        }
        if (is_array($data)) {
            $res = array();
            foreach ($data as $k => $v) $res[$k] = $this->toPlain($v, $depth + 1);
            return $res;
        }
        if (is_string($data) && !mb_check_encoding($data, 'UTF-8')) {
            return 'base64:' . base64_encode($data);
        }
        return $data;
    }

    // ------------------------------------------------------------------
    // Пути и сессия
    // ------------------------------------------------------------------
    function getSessionDir()
    {
        $dir = $this->config['TGM_SESSION_DIR'];
        if ($dir == '') $dir = ROOT . 'cms' . DIRECTORY_SEPARATOR . 'telegram_mtproto';
        return rtrim($dir, '/\\');
    }

    function getSessionPath()
    {
        return $this->getSessionDir() . DIRECTORY_SEPARATOR . 'session.madeline';
    }

    function getCachePath()
    {
        return ROOT . 'cms' . DIRECTORY_SEPARATOR . 'cached' . DIRECTORY_SEPARATOR . 'telegram_mtproto';
    }

    function ensureDir($dir)
    {
        if (!is_dir($dir)) @mkdir($dir, 0770, true);
        return is_dir($dir);
    }

    function protectSessionDir()
    {
        $dir = $this->getSessionDir();
        $this->ensureDir($dir);
        // запрет доступа к файлам сессии из веба (Apache)
        if (!file_exists($dir . DIRECTORY_SEPARATOR . '.htaccess')) {
            @file_put_contents($dir . DIRECTORY_SEPARATOR . '.htaccess', "Require all denied\nDeny from all\n");
        }
    }

    function deleteSession()
    {
        $path = $this->getSessionPath();
        $this->rrmdir($path);
        foreach (glob($path . '*') ?: array() as $f) $this->rrmdir($f);
    }

    function rrmdir($path)
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) as $f) {
                if ($f == '.' || $f == '..') continue;
                $this->rrmdir($path . DIRECTORY_SEPARATOR . $f);
            }
            @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
    }

    // ------------------------------------------------------------------
    // Состояние авторизации (таблица tgm_auth, одна строка)
    // ------------------------------------------------------------------
    function getAuth()
    {
        $rec = SQLSelectOne("SELECT * FROM tgm_auth WHERE ID=1");
        if (!isset($rec['ID'])) {
            $rec = array('ID' => 1, 'STATE' => 'none', 'ACTION' => '', 'VALUE' => '', 'MESSAGE' => '', 'UPDATED' => date('Y-m-d H:i:s'));
            SQLInsert('tgm_auth', $rec);
            $rec = SQLSelectOne("SELECT * FROM tgm_auth WHERE ID=1");
        }
        return $rec;
    }

    function setAuth($fields)
    {
        $rec = $this->getAuth();
        foreach ($fields as $k => $v) $rec[$k] = $v;
        $rec['UPDATED'] = date('Y-m-d H:i:s');
        SQLUpdate('tgm_auth', $rec);
        return $rec;
    }

    /**
     * Запрос действия авторизации из админки. Выполняет его цикл.
     * $action: login_bot | login_phone | code | password | logout | reset
     */
    function requestAuthAction($action, $value = '')
    {
        $this->setAuth(array('ACTION' => $action, 'VALUE' => $value, 'MESSAGE' => ''));
        setGlobal('cycle_telegram_mtprotoControl', 'restart');
    }

    // ------------------------------------------------------------------
    // BackEnd
    // ------------------------------------------------------------------
    function admin(&$out)
    {
        $this->getConfig();

        $run = gg('cycle_telegram_mtprotoRun');
        $out['CYCLERUN'] = ($run && (time() - $run) < 90) ? 1 : 0;

        // ---- AJAX: лог модуля
        global $getlog, $filter, $limit;
        if ($getlog) {
            header("HTTP/1.0: 200 OK\n");
            header('Content-Type: text/html; charset=utf-8');
            if (!$limit) $limit = 50;
            if (defined('SETTINGS_SYSTEM_DEBMES_PATH') && SETTINGS_SYSTEM_DEBMES_PATH != '') {
                $path = SETTINGS_SYSTEM_DEBMES_PATH;
            } elseif (defined('LOG_DIRECTORY') && LOG_DIRECTORY != '') {
                $path = LOG_DIRECTORY;
            } else {
                $path = ROOT . 'cms/debmes';
            }
            $filename = $path . '/' . date('Y-m-d') . '_telegram_mtproto.log';
            if (!file_exists($filename)) {
                echo "Empty log...";
                exit;
            }
            $lines = array_reverse(explode("\n", LoadFile($filename)));
            $res_lines = array();
            foreach ($lines as $line) {
                if (trim($line) == '') continue;
                if ($filter && !preg_match('/' . preg_quote($filter, '/') . '/is', $line)) continue;
                $res_lines[] = htmlspecialchars($line);
                if (count($res_lines) >= $limit) break;
            }
            echo implode("<br/>", $res_lines);
            exit;
        }

        // ---- AJAX: состояние авторизации
        global $authstatus;
        if ($authstatus) {
            header("HTTP/1.0: 200 OK\n");
            header('Content-Type: application/json; charset=utf-8');
            $auth = $this->getAuth();
            echo json_encode(array(
                'state' => $auth['STATE'],
                'action' => $auth['ACTION'],
                'message' => $auth['MESSAGE'],
                'me' => $auth['ME_NAME'] ?? '',
                'cycle' => $out['CYCLERUN'],
            ), JSON_UNESCAPED_UNICODE);
            exit;
        }

        // ---- AJAX: отправка из processSubscription
        global $sendMessage;
        if ($sendMessage) {
            header("HTTP/1.0: 200 OK\n");
            header('Content-Type: text/html; charset=utf-8');
            $user = gr('user');
            $text = gr('text');
            $image = gr('image');
            $silent = gr('silent');
            if ($silent === '') $silent = NULL;
            if ($image != '' && file_exists($image)) {
                $this->sendImageToUser($user, $image, $text, null, '', $silent);
            } elseif ($text != '') {
                $this->sendMessageToUser($user, $text, null, '', $silent);
            }
            echo "Ok";
            exit;
        }

        // ---- Авторизация (кнопки в админке)
        $auth_action = gr('auth_action');
        if ($auth_action != '') {
            if ($auth_action == 'login_bot') {
                $this->requestAuthAction('login_bot', '');
            } elseif ($auth_action == 'login_phone') {
                $phone = preg_replace('/[^0-9+]/', '', gr('phone'));
                if ($phone != '') {
                    $this->config['TGM_PHONE'] = $phone;
                    $this->saveConfig();
                    $this->requestAuthAction('login_phone', $phone);
                }
            } elseif ($auth_action == 'code') {
                $this->requestAuthAction('code', trim(gr('code')));
            } elseif ($auth_action == 'password') {
                $this->requestAuthAction('password', gr('password'));
            } elseif ($auth_action == 'signup') {
                $this->requestAuthAction('signup', trim(gr('first_name')) . "\n" . trim(gr('last_name')));
            } elseif ($auth_action == 'logout') {
                $this->requestAuthAction('logout', '');
            } elseif ($auth_action == 'reset') {
                $this->requestAuthAction('reset', '');
            }
            $this->redirect("?tab=auth");
        }

        $auth = $this->getAuth();
        $out['AUTH_STATE'] = $auth['STATE'];
        $out['AUTH_ACTION'] = $auth['ACTION'];
        $out['AUTH_MESSAGE'] = $auth['MESSAGE'];
        $out['ME_ID'] = $auth['ME_ID'] ?? '';
        $out['ME_NAME'] = $auth['ME_NAME'] ?? '';
        $out['ME_USERNAME'] = $auth['ME_USERNAME'] ?? '';
        $out['ME_IS_BOT'] = $auth['ME_IS_BOT'] ?? '';
        $out['ME_PHONE'] = $auth['ME_PHONE'] ?? '';

        $out['VENDOR_OK'] = file_exists(DIR_MODULES . $this->name . '/vendor/autoload.php') ? 1 : 0;
        $out['PHP_VERSION'] = PHP_VERSION;
        $out['PHP_OK'] = version_compare(PHP_VERSION, '8.2.4', '>=') ? 1 : 0;

        foreach (array('TGM_API_ID', 'TGM_API_HASH', 'TGM_MODE', 'TGM_BOT_TOKEN', 'TGM_PHONE', 'TGM_SESSION_DIR',
                     'TGM_STORAGE', 'TGM_COUNT_ROW', 'TGM_PLAYER', 'TGM_DEBUG', 'TGM_MP_LOG_LEVEL', 'TGM_REG_USER',
                     'TGM_IGNORE_UNKNOWN', 'TGM_IGNORE_GROUPS', 'TGM_USEPROXY', 'TGM_PROXY_TYPE', 'TGM_PROXY_URL',
                     'TGM_PROXY_LOGIN', 'TGM_PROXY_PASSWORD', 'TGM_PROXY_SECRET', 'TGM_IPRESOLV', 'TGM_MAX_RETRY', 'TGM_QUEUE_BATCH') as $k) {
            $out[$k] = $this->config[$k];
        }
        $out['HISTORY_ONLY_ERRORS'] = $this->config['TGM_HISTORY_ONLY_ERRORS'];
        $out['HISTORY_DAYS'] = $this->config['TGM_HISTORY_DAYS'];
        if (!$out['TGM_PROXY_TYPE']) $out['TGM_PROXY_TYPE'] = 2;
        if (!$out['TGM_IPRESOLV']) $out['TGM_IPRESOLV'] = 'any';

        $q = SQLSelectOne("SELECT COUNT(*) AS CNT FROM tgm_queue WHERE STATUS IN (0,3)");
        $out['QUEUE_PENDING'] = (int)($q['CNT'] ?? 0);
        $q = SQLSelectOne("SELECT COUNT(*) AS CNT FROM tgm_queue WHERE STATUS=2");
        $out['QUEUE_ERRORS'] = (int)($q['CNT'] ?? 0);

        $out['SUPPORT_UNICODE'] = false;
        $out['SAVE_UNICODE'] = false;
        $collation = SQLSelectOne("SHOW COLLATION WHERE COLLATION='utf8mb4_unicode_ci';");
        if (isset($collation['Collation'])) {
            $out['SUPPORT_UNICODE'] = true;
            $out['SAVE_UNICODE'] = $this->config['TGM_SAVE_UNICODE'];
        }

        if ($this->data_source == 'telegram_mtproto' || $this->data_source == '') {
            if ($this->view_mode == 'update_settings') {
                $old_mode = $this->config['TGM_MODE'];
                $old_token = $this->config['TGM_BOT_TOKEN'];
                $old_api = $this->config['TGM_API_ID'] . ':' . $this->config['TGM_API_HASH'];

                $this->config['TGM_API_ID'] = preg_replace('/[^0-9]/', '', gr('tgm_api_id'));
                $this->config['TGM_API_HASH'] = trim(gr('tgm_api_hash'));
                $this->config['TGM_MODE'] = gr('tgm_mode') == 'user' ? 'user' : 'bot';
                $this->config['TGM_BOT_TOKEN'] = trim(gr('tgm_bot_token'));
                $this->config['TGM_SESSION_DIR'] = trim(gr('tgm_session_dir'));
                $this->config['TGM_STORAGE'] = gr('tgm_storage');
                $this->config['TGM_COUNT_ROW'] = gr('tgm_count_row', 'int');
                $this->config['TGM_PLAYER'] = gr('tgm_player');
                $this->config['TGM_DEBUG'] = gr('tgm_debug');
                $this->config['TGM_MP_LOG_LEVEL'] = gr('tgm_mp_log_level');
                $this->config['TGM_REG_USER'] = gr('tgm_reg_user');
                $this->config['TGM_IGNORE_UNKNOWN'] = gr('tgm_ignore_unknown');
                $this->config['TGM_IGNORE_GROUPS'] = gr('tgm_ignore_groups');
                $this->config['TGM_USEPROXY'] = gr('tgm_useproxy');
                $this->config['TGM_PROXY_TYPE'] = gr('tgm_proxy_type');
                $this->config['TGM_PROXY_URL'] = gr('tgm_proxy_url');
                $this->config['TGM_PROXY_LOGIN'] = gr('tgm_proxy_login');
                $this->config['TGM_PROXY_PASSWORD'] = gr('tgm_proxy_password');
                $this->config['TGM_PROXY_SECRET'] = trim(gr('tgm_proxy_secret'));
                // ссылка вида tg://proxy?server=..&port=..&secret=.. или https://t.me/proxy?...
                $purl = trim($this->config['TGM_PROXY_URL']);
                if (preg_match('~^(tg://|https?://t\.me/)(proxy|socks)\?~i', $purl, $pm)) {
                    parse_str(parse_url($purl, PHP_URL_QUERY) ?? '', $q);
                    if (!empty($q['server'])) {
                        $this->config['TGM_PROXY_URL'] = $q['server'] . ':' . ($q['port'] ?? ($pm[2] == 'proxy' ? 443 : 1080));
                        if (strtolower($pm[2]) == 'proxy') {
                            $this->config['TGM_PROXY_TYPE'] = 3;
                            $this->config['TGM_PROXY_SECRET'] = $q['secret'] ?? '';
                        } else {
                            $this->config['TGM_PROXY_TYPE'] = 2;
                            if (isset($q['user'])) $this->config['TGM_PROXY_LOGIN'] = $q['user'];
                            if (isset($q['pass'])) $this->config['TGM_PROXY_PASSWORD'] = $q['pass'];
                        }
                        $this->config['TGM_USEPROXY'] = 1;
                    }
                }
                $this->config['TGM_HISTORY_ONLY_ERRORS'] = gr('tgm_history_only_errors');
                $this->config['TGM_HISTORY_DAYS'] = gr('tgm_history_days', 'int');
                $this->config['TGM_MAX_RETRY'] = gr('tgm_max_retry', 'int');
                $this->config['TGM_QUEUE_BATCH'] = gr('tgm_queue_batch', 'int');
                $ipresolv = gr('tgm_ipresolv');
                $this->config['TGM_IPRESOLV'] = preg_match("/^(any|ipv4|ipv6)$/", $ipresolv) ? $ipresolv : 'any';

                $save_unicode = gr('tgm_save_unicode');
                $this->config['TGM_SAVE_UNICODE'] = $save_unicode;
                if ($save_unicode == "1") {
                    SQLExec("ALTER TABLE tgm_history CHANGE COLUMN `MESSAGE` `MESSAGE` TEXT NULL DEFAULT NULL COLLATE 'utf8mb4_unicode_ci'");
                    SQLExec("ALTER TABLE tgm_history CHANGE COLUMN `RAW` `RAW` MEDIUMTEXT NULL DEFAULT NULL COLLATE 'utf8mb4_unicode_ci'");
                }
                $this->saveConfig();
                $this->info("Save config");

                // смена режима/токена/API ID требует новой сессии
                $new_api = $this->config['TGM_API_ID'] . ':' . $this->config['TGM_API_HASH'];
                if ($old_mode != $this->config['TGM_MODE'] || $old_api != $new_api ||
                    ($this->config['TGM_MODE'] == 'bot' && $old_token != $this->config['TGM_BOT_TOKEN'])) {
                    $this->requestAuthAction('reset', '');
                    $this->info("Credentials changed - session will be recreated");
                } else {
                    setGlobal('cycle_telegram_mtprotoControl', 'restart');
                }
                $this->redirect("?tab=" . $this->tab);
            }
            if ($this->view_mode == 'user_edit') $this->edit_user($out, $this->id);
            if ($this->view_mode == 'cmd_edit') $this->edit_cmd($out, $this->id);
            if ($this->view_mode == 'event_edit') $this->edit_event($out, $this->id);
            if ($this->view_mode == 'user_delete') {
                $this->delete_user($this->id);
                $this->redirect("?");
            }
            if ($this->view_mode == 'cmd_delete') {
                $this->delete_cmd($this->id);
                $this->redirect("?tab=cmd");
            }
            if ($this->view_mode == 'event_delete') {
                $this->delete_event($this->id);
                $this->redirect("?tab=events");
            }
            if ($this->view_mode == 'history_delete') {
                $this->delete_history($this->id);
                $this->redirect("?tab=history");
            }
            if ($this->view_mode == 'queue_delete') {
                SQLExec("DELETE FROM tgm_queue WHERE ID='" . (int)$this->id . "'");
                $this->redirect("?tab=queue");
            }
            if ($this->view_mode == 'queue_retry') {
                SQLExec("UPDATE tgm_queue SET STATUS=0, TRIES=0 WHERE ID='" . (int)$this->id . "'");
                $this->redirect("?tab=queue");
            }
            if ($this->view_mode == 'queue_clear') {
                SQLExec("DELETE FROM tgm_queue WHERE STATUS IN (1,2)");
                $this->redirect("?tab=queue");
            }
            if ($this->view_mode == 'export_command') $this->export_command($out, $this->id);
            if ($this->view_mode == 'import_command') $this->import_command($out);
            if ($this->view_mode == 'export_event') $this->export_event($out, $this->id);
            if ($this->view_mode == 'import_event') $this->import_event($out);

            if ($this->view_mode == '' || $this->view_mode == 'search_ms') {
                if ($this->tab == 'cmd') {
                    $this->tgm_cmd($out);
                } elseif ($this->tab == 'events') {
                    $this->tgm_events($out);
                } elseif ($this->tab == 'history') {
                    $this->tgm_history($out);
                } elseif ($this->tab == 'queue') {
                    $this->tgm_queue($out);
                } elseif ($this->tab == 'log') {
                    $this->tgm_log($out);
                } elseif ($this->tab == 'auth') {
                    // данные уже в $out
                } else {
                    $this->tgm_users($out);
                }
            }
        }

        global $update_user_info;
        if ($update_user_info) {
            $this->info("Update user info requested");
            $this->enqueue('updateUsersInfo', array());
            $this->redirect("?");
        }
    }

    function edit_user(&$out, $id)
    {
        require(DIR_MODULES . $this->name . '/user_edit.inc.php');
    }

    function edit_cmd(&$out, $id)
    {
        require(DIR_MODULES . $this->name . '/cmd_edit.inc.php');
    }

    function edit_event(&$out, $id)
    {
        require(DIR_MODULES . $this->name . '/event_edit.inc.php');
    }

    // ------------------------------------------------------------------
    // Экспорт / импорт (как в оригинале)
    // ------------------------------------------------------------------
    function removeBOM($data)
    {
        return preg_replace("/^\xEF\xBB\xBF/", '', $data);
    }

    function export_file($filename, $data)
    {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header("Content-Transfer-Encoding: binary");
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        print $data;
        exit;
    }

    function export_rec($table, $data, $overwrite)
    {
        $data = json_decode($this->removeBOM($data), true);
        if (!is_array($data)) return;
        unset($data['ID']);
        $rec = SQLSelectOne("SELECT * FROM " . $table . " WHERE TITLE='" . DBSafe($data["TITLE"]) . "'");
        if (isset($rec['ID'])) {
            if ($overwrite) {
                $data['ID'] = $rec['ID'];
                SQLUpdate($table, $data);
            } else {
                $data["TITLE"] .= "_copy";
                SQLInsert($table, $data);
            }
        } else {
            SQLInsert($table, $data);
        }
    }

    function export_command(&$out, $id)
    {
        $command = SQLSelectOne("SELECT * FROM tgm_cmd WHERE ID='" . (int)$id . "'");
        unset($command['ID']);
        $this->export_file("Command_TelegramMTProto_" . urlencode($command['TITLE']) . ".txt", json_encode($command));
    }

    function import_command(&$out)
    {
        global $file, $overwrite;
        $this->export_rec("tgm_cmd", LoadFile($file), $overwrite);
        $this->redirect("?tab=cmd");
    }

    function export_event(&$out, $id)
    {
        $event = SQLSelectOne("SELECT * FROM tgm_event WHERE ID='" . (int)$id . "'");
        unset($event['ID']);
        $this->export_file("Event_TelegramMTProto_" . urlencode($event['TITLE']) . ".txt", json_encode($event));
    }

    function import_event(&$out)
    {
        global $file, $overwrite;
        $this->export_rec("tgm_event", LoadFile($file), $overwrite);
        $this->redirect("?tab=events");
    }

    function delete_user($id)
    {
        $id = (int)$id;
        SQLExec("DELETE FROM tgm_user WHERE ID='" . $id . "'");
        SQLExec("DELETE FROM tgm_user_cmd WHERE USER_ID='" . $id . "'");
    }

    function delete_cmd($id)
    {
        $id = (int)$id;
        SQLExec("DELETE FROM tgm_cmd WHERE ID='" . $id . "'");
        SQLExec("DELETE FROM tgm_user_cmd WHERE CMD_ID='" . $id . "'");
    }

    function delete_event($id)
    {
        SQLExec("DELETE FROM tgm_event WHERE ID='" . (int)$id . "'");
    }

    function delete_history($id)
    {
        SQLExec("DELETE FROM tgm_history WHERE ID='" . (int)$id . "'");
    }

    function tgm_users(&$out)
    {
        require(DIR_MODULES . $this->name . '/tgm_users.inc.php');
    }

    function tgm_log(&$out)
    {
        require(DIR_MODULES . $this->name . '/tgm_log.inc.php');
    }

    function tgm_cmd(&$out)
    {
        require(DIR_MODULES . $this->name . '/tgm_cmd.inc.php');
    }

    function tgm_events(&$out)
    {
        require(DIR_MODULES . $this->name . '/tgm_events.inc.php');
    }

    function tgm_history(&$out)
    {
        require(DIR_MODULES . $this->name . '/tgm_history.inc.php');
    }

    function tgm_queue(&$out)
    {
        require(DIR_MODULES . $this->name . '/tgm_queue.inc.php');
    }

    // ------------------------------------------------------------------
    // Клавиатуры (формат Bot API — MadelineProto сам конвертирует в MTProto)
    // ------------------------------------------------------------------
    function isBot()
    {
        if ($this->mtproto) {
            try {
                return (bool)$this->mtproto->isSelfBot();
            } catch (\Throwable $e) {
            }
        }
        $auth = $this->getAuth();
        if (isset($auth['ME_IS_BOT']) && $auth['ME_IS_BOT'] !== '') return (bool)$auth['ME_IS_BOT'];
        return $this->config['TGM_MODE'] != 'user';
    }

    function getKeyb($user)
    {
        // Reply-клавиатуры доступны только ботам
        if (!$this->isBot()) return '';
        if ($user['CMD'] == 0) {
            return $this->buildKeyBoardArray(array(), false, true, false);
        }
        $option = array();
        $sql = "SELECT * FROM tgm_cmd where ACCESS=3 or ((select count(*) from tgm_user_cmd where tgm_cmd.ID=tgm_user_cmd.CMD_ID and tgm_user_cmd.USER_ID=" . (int)$user['ID'] . ")>0 and ACCESS>0) order by tgm_cmd.PRIORITY desc, tgm_cmd.TITLE;";
        $rec = SQLSelect($sql);
        foreach ($rec as $row) {
            $view = false;
            if ($row["SHOW_MODE"] == 1) {
                $view = true;
            } elseif ($row["SHOW_MODE"] == 3 && $row["LINKED_OBJECT"] && $row["LINKED_PROPERTY"]) {
                $val = gg($row["LINKED_OBJECT"] . "." . $row["LINKED_PROPERTY"]);
                if ($val != '') {
                    if ($row["CONDITION"] == 1 && $val == $row["CONDITION_VALUE"]) $view = true;
                    if ($row["CONDITION"] == 2 && $val > $row["CONDITION_VALUE"]) $view = true;
                    if ($row["CONDITION"] == 3 && $val < $row["CONDITION_VALUE"]) $view = true;
                    if ($row["CONDITION"] == 4 && $val <> $row["CONDITION_VALUE"]) $view = true;
                }
            }
            if ($view) $option[] = $row["TITLE"];
        }
        $count_row = (int)$this->config['TGM_COUNT_ROW'];
        if ($count_row < 1) $count_row = 3;
        $option = array_chunk($option, $count_row);
        return $this->buildKeyBoardArray($option, false, true, true);
    }

    function buildKeyBoardArray(array $options, $onetime = false, $resize = true, $selective = true)
    {
        if (count($options) == 0) {
            return array('remove_keyboard' => true);
        }
        $rows = array();
        foreach ($options as $row) {
            $r = array();
            foreach ((array)$row as $btn) {
                $r[] = is_array($btn) ? $btn : array('text' => (string)$btn);
            }
            $rows[] = $r;
        }
        return array('keyboard' => $rows, 'one_time_keyboard' => (bool)$onetime, 'resize_keyboard' => (bool)$resize, 'selective' => (bool)$selective);
    }

    // совместимость с оригиналом: $this->telegramBot->buildKeyBoard(...)
    function buildKeyBoard($user_or_options, $key = NULL)
    {
        if ($key === NULL && is_array($user_or_options) && !isset($user_or_options['ID'])) {
            return $this->buildKeyBoardArray($user_or_options);
        }
        return $this->buildKeyboardFor($user_or_options, $key);
    }

    function buildKeyboardFor($user, $key)
    {
        if (!$this->isBot()) return '';
        if ($key == NULL) return $this->getKeyb($user);
        return $this->buildKeyBoardArray($key, false, true);
    }

    function buildInlineKeyboardButton($text, $url = "", $callback_data = "", $switch_inline_query = NULL, $switch_inline_query_current_chat = NULL)
    {
        $btn = array('text' => $text);
        if ($url != "") {
            $btn['url'] = $url;
        } elseif ($callback_data != "") {
            $btn['callback_data'] = $callback_data;
        } elseif ($switch_inline_query !== NULL) {
            $btn['switch_inline_query'] = $switch_inline_query;
        } elseif ($switch_inline_query_current_chat !== NULL) {
            $btn['switch_inline_query_current_chat'] = $switch_inline_query_current_chat;
        }
        return $btn;
    }

    function buildInlineKeyBoard(array $option)
    {
        return array('inline_keyboard' => $option);
    }

    /** reply_markup: принимает массив или JSON-строку (как в старом модуле) */
    function normalizeMarkup($markup)
    {
        if ($markup === '' || $markup === NULL) return NULL;
        if (is_string($markup)) {
            $m = json_decode($markup, true);
            return is_array($m) ? $m : NULL;
        }
        return is_array($markup) ? $markup : NULL;
    }

    // ------------------------------------------------------------------
    // Пользователи
    // ------------------------------------------------------------------
    function getUsers($where)
    {
        $query = "SELECT * FROM tgm_user";
        if ($where != "") $query .= " WHERE " . $where;
        return SQLSelect($query);
    }

    function getUserName($chat_id)
    {
        $user = SQLSelectOne("SELECT * FROM tgm_user WHERE USER_ID='" . DBSafe($chat_id) . "'");
        if (isset($user['NAME'])) return $user['NAME'];
        return "Unknow";
    }

    function whereUser($user_id)
    {
        return '(USER_ID="' . DBSafe($user_id) . '" OR NAME LIKE "' . DBSafe($user_id) . '")';
    }

    /** Peer для MTProto: ID (в т.ч. -100... для каналов), @username, телефон или 'me' */
    function peerOf($user)
    {
        $peer = $user['USER_ID'];
        if ($peer === '0' || $peer === 0 || $peer === '') $peer = $user['NAME'];
        return $this->normalizePeer($peer);
    }

    function normalizePeer($peer)
    {
        if (is_int($peer)) return $peer;
        $peer = trim((string)$peer);
        if (preg_match('/^-?[0-9]+$/', $peer)) return (int)$peer;
        return $peer;
    }

    // ------------------------------------------------------------------
    // Очередь и выполнение операций
    // ------------------------------------------------------------------

    /**
     * Ставит операцию в очередь отправки (используется вне цикла).
     */
    function enqueue($op, array $params)
    {
        $rec = array(
            'CREATED' => date('Y-m-d H:i:s'),
            'METHOD' => $op,
            'PARAMS' => json_encode($params, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'STATUS' => self::Q_NEW,
            'TRIES' => 0,
        );
        $id = SQLInsert('tgm_queue', $rec);
        $this->debug("Queued #" . $id . " " . $op);
        return array('ok' => true, 'queued' => $id);
    }

    /**
     * Единая точка: внутри цикла выполняет сразу, иначе — через очередь.
     */
    function op($op, array $params)
    {
        if ($this->mtproto) {
            return $this->executeOp($op, $params, true);
        }
        return $this->enqueue($op, $params);
    }

    /**
     * Выполняет операцию через MTProto. Вызывается только внутри цикла.
     */
    function executeOp($op, array $p, $log_history = true)
    {
        $api = $this->mtproto;
        if (!$api) return array('ok' => false, 'description' => 'MTProto is not running');
        $res = array('ok' => true, 'op' => $op, 'content' => $p);
        try {
            switch ($op) {
                case 'sendMessage':
                    $args = array(
                        'peer' => $p['peer'],
                        'message' => (string)$p['text'],
                        'parse_mode' => $p['parse_mode'] ?? 'HTML',
                    );
                    $this->applyCommonArgs($args, $p);
                    if (!empty($p['no_webpage'])) $args['no_webpage'] = true;
                    $res['result'] = $api->messages->sendMessage($args);
                    break;

                case 'sendMedia':
                    $args = array(
                        'peer' => $p['peer'],
                        'media' => $this->prepareMedia($p['media']),
                        'message' => (string)($p['caption'] ?? ''),
                        'parse_mode' => $p['parse_mode'] ?? 'HTML',
                    );
                    $this->applyCommonArgs($args, $p);
                    $res['result'] = $api->messages->sendMedia($args);
                    break;

                case 'sendMultiMedia':
                    $multi = array();
                    foreach ($p['items'] as $i => $item) {
                        $single = array('_' => 'inputSingleMedia', 'media' => $this->prepareMedia($item['media']), 'message' => '');
                        $caption = $item['caption'] ?? ($i == 0 ? ($p['caption'] ?? '') : '');
                        if ($caption != '') {
                            $parsed = $api->botAPIToMTProto(array('message' => $caption, 'parse_mode' => $p['parse_mode'] ?? 'HTML'));
                            $single['message'] = $parsed['message'];
                            if (!empty($parsed['entities'])) $single['entities'] = $parsed['entities'];
                        }
                        $multi[] = $single;
                    }
                    $args = array('peer' => $p['peer'], 'multi_media' => $multi);
                    if (!empty($p['silent'])) $args['silent'] = true;
                    $res['result'] = $api->messages->sendMultiMedia($args);
                    break;

                case 'editMessage':
                    $args = array('peer' => $p['peer'], 'id' => (int)$p['id']);
                    if (isset($p['text'])) $args['message'] = (string)$p['text'];
                    if (isset($p['media'])) $args['media'] = $this->prepareMedia($p['media']);
                    if (isset($p['text']) || isset($p['media'])) $args['parse_mode'] = $p['parse_mode'] ?? 'HTML';
                    $markup = $this->normalizeMarkup($p['reply_markup'] ?? NULL);
                    if ($markup) $args['reply_markup'] = $markup;
                    $res['result'] = $api->messages->editMessage($args);
                    break;

                case 'deleteMessages':
                    $peer = $p['peer'];
                    $ids = array_map('intval', (array)$p['ids']);
                    if (is_int($peer) && $peer < -1000000000000) {
                        $res['result'] = $api->channels->deleteMessages(array('channel' => $peer, 'id' => $ids));
                    } else {
                        $res['result'] = $api->messages->deleteMessages(array('revoke' => true, 'id' => $ids));
                    }
                    break;

                case 'setTyping':
                    $res['result'] = $api->messages->setTyping(array('peer' => $p['peer'], 'action' => $this->chatAction($p['action'] ?? 'typing')));
                    $log_history = false;
                    break;

                case 'answerCallback':
                    $args = array('query_id' => $p['query_id'], 'cache_time' => (int)($p['cache_time'] ?? 0));
                    if (($p['text'] ?? '') !== '') $args['message'] = (string)$p['text'];
                    if (!empty($p['alert'])) $args['alert'] = true;
                    if (!empty($p['url'])) $args['url'] = $p['url'];
                    $res['result'] = $api->messages->setBotCallbackAnswer($args);
                    $log_history = false;
                    break;

                case 'sendReaction':
                    $reactions = array();
                    foreach ((array)$p['reactions'] as $emoji) {
                        if ($emoji !== '') $reactions[] = array('_' => 'reactionEmoji', 'emoticon' => $emoji);
                    }
                    $res['result'] = $api->messages->sendReaction(array(
                        'peer' => $p['peer'], 'msg_id' => (int)$p['msg_id'], 'reaction' => $reactions, 'big' => !empty($p['big']),
                    ));
                    break;

                case 'forwardMessages':
                    $res['result'] = $api->messages->forwardMessages(array(
                        'from_peer' => $p['from_peer'],
                        'to_peer' => $p['to_peer'],
                        'id' => array_map('intval', (array)$p['ids']),
                        'drop_author' => !empty($p['drop_author']),
                        'silent' => !empty($p['silent']),
                    ));
                    break;

                case 'pinMessage':
                    $res['result'] = $api->messages->updatePinnedMessage(array(
                        'peer' => $p['peer'], 'id' => (int)$p['id'], 'unpin' => !empty($p['unpin']), 'silent' => !empty($p['silent']),
                    ));
                    break;

                case 'readHistory':
                    $peer = $p['peer'];
                    if (is_int($peer) && $peer < -1000000000000) {
                        $res['result'] = $api->channels->readHistory(array('channel' => $peer, 'max_id' => (int)($p['max_id'] ?? 0)));
                    } else {
                        $res['result'] = $api->messages->readHistory(array('peer' => $peer, 'max_id' => (int)($p['max_id'] ?? 0)));
                    }
                    $log_history = false;
                    break;

                case 'updateUsersInfo':
                    foreach ($this->getUsers('') as $user) $this->updateInfo($user);
                    $log_history = false;
                    break;

                case 'sendStory':
                    $m = $p['media'];
                    if (empty($m['kind'])) {
                        $m['kind'] = preg_match('/\.(mp4|mov|webm|mkv)$/i', $m['path'] ?? '') ? 'video' : 'photo';
                    }
                    $args = array(
                        'peer' => $p['peer'],
                        'media' => $this->prepareMedia($m),
                        'privacy_rules' => $this->storyPrivacy($p['privacy'] ?? 'all'),
                        'pinned' => !empty($p['pinned']),
                        'noforwards' => !empty($p['noforwards']),
                    );
                    if (!empty($p['period']) && (int)$p['period'] != 86400) $args['period'] = (int)$p['period'];
                    if (($p['caption'] ?? '') !== '') {
                        $parsed = $api->botAPIToMTProto(array('message' => (string)$p['caption'], 'parse_mode' => $p['parse_mode'] ?? 'HTML'));
                        $args['caption'] = $parsed['message'];
                        if (!empty($parsed['entities'])) $args['entities'] = $parsed['entities'];
                    }
                    $res['result'] = $api->stories->sendStory($args);
                    break;

                case 'deleteStories':
                    $res['result'] = $api->stories->deleteStories(array('peer' => $p['peer'], 'id' => array_map('intval', (array)$p['ids'])));
                    break;

                case 'chatMember':
                    $res['result'] = $this->execChatMember($p);
                    break;

                case 'chatEdit':
                    $res['result'] = $this->execChatEdit($p);
                    break;

                case 'api':
                    // Произвольный метод MTProto: 'messages.getHistory', 'contacts.resolveUsername', ...
                    $res['result'] = $this->callRaw($p['method'], $p['params'] ?? array());
                    $log_history = !empty($p['log']);
                    break;

                default:
                    throw new Exception("Unknown operation: " . $op);
            }
        } catch (\Throwable $e) {
            $res['ok'] = false;
            $res['error_code'] = method_exists($e, 'getCode') ? $e->getCode() : 0;
            $res['description'] = $e->getMessage();
            $res['retryable'] = $this->isRetryable($e);
            $this->warning("MTProto error in " . $op . ": " . $e->getMessage());
        }

        if ($res['ok'] && isset($res['result']) && is_array($res['result'])) {
            try {
                if (in_array($op, array('sendMessage', 'sendMedia', 'editMessage'))) {
                    $res['message'] = $api->extractMessage($res['result']);
                    $res['message_id'] = $res['message']['id'] ?? 0;
                }
            } catch (\Throwable $e) {
            }
        }

        if ($log_history) {
            $this->saveData($this->normalizeOutgoing($op, $p, $res), $res['ok'] ? 1 : 2);
        }
        return $res;
    }

    /** Общие параметры отправки: клавиатура, тихий режим, ответ на сообщение, flags */
    function applyCommonArgs(array &$args, array $p)
    {
        $markup = $this->normalizeMarkup($p['reply_markup'] ?? NULL);
        if ($markup) $args['reply_markup'] = $markup;
        if (!empty($p['silent'])) $args['silent'] = true;
        if (!empty($p['reply_to'])) {
            $args['reply_to'] = array('_' => 'inputReplyToMessage', 'reply_to_msg_id' => (int)$p['reply_to']);
        }
        if (!empty($p['schedule_date'])) $args['schedule_date'] = (int)$p['schedule_date'];
        if (!empty($p['flags']) && is_array($p['flags'])) {
            foreach ($p['flags'] as $k => $v) {
                if ($k == 'reply_to_message_id') {
                    $args['reply_to'] = array('_' => 'inputReplyToMessage', 'reply_to_msg_id' => (int)$v);
                } elseif ($k == 'disable_web_page_preview') {
                    $args['no_webpage'] = (bool)$v;
                } elseif ($k == 'disable_notification') {
                    $args['silent'] = (bool)$v;
                } elseif ($k == 'protect_content') {
                    $args['noforwards'] = (bool)$v;
                } else {
                    $args[$k] = $v;
                }
            }
        }
    }

    /** Вызов любого метода MTProto по имени "namespace.method" */
    function callRaw($method, array $params = array())
    {
        $api = $this->mtproto;
        if (!$api) throw new Exception('MTProto is not running');
        $parts = explode('.', $method, 2);
        if (count($parts) == 2) {
            list($ns, $m) = $parts;
            return $api->$ns->$m($params);
        }
        // высокоуровневые методы MadelineProto: getInfo, getFullInfo, getSelf, ...
        return call_user_func_array(array($api, $method), array_values($params));
    }

    // ------------------------------------------------------------------
    // Сторис, модерация, управление чатами (выполняются в цикле)
    // ------------------------------------------------------------------
    function storyPrivacy($privacy)
    {
        if (is_array($privacy)) return $privacy;
        switch ($privacy) {
            case 'contacts':
                return array(array('_' => 'inputPrivacyValueAllowContacts'));
            case 'close_friends':
                return array(array('_' => 'inputPrivacyValueAllowCloseFriends'));
            default:
                return array(array('_' => 'inputPrivacyValueAllowAll'));
        }
    }

    /** Права ChatBannedRights: $rights = ['send_messages'=>true, ...], true = ЗАПРЕЩЕНО */
    function bannedRights(array $rights, $until = 0)
    {
        $r = array('_' => 'chatBannedRights', 'until_date' => (int)$until);
        foreach ($rights as $k => $v) {
            if ($v) $r[$k] = true;
        }
        return $r;
    }

    /** Все запреты на отправку (мут) */
    function muteRights()
    {
        $keys = array('send_messages', 'send_media', 'send_stickers', 'send_gifs', 'send_games', 'send_inline', 'embed_links',
            'send_polls', 'send_photos', 'send_videos', 'send_roundvideos', 'send_audios', 'send_voices', 'send_docs', 'send_plain');
        return array_fill_keys($keys, true);
    }

    /** Права администратора ChatAdminRights по умолчанию (модератор) */
    function adminRights($rights = NULL)
    {
        if ($rights === NULL || $rights === true) {
            $rights = array('change_info' => true, 'delete_messages' => true, 'ban_users' => true, 'invite_users' => true,
                'pin_messages' => true, 'manage_call' => true, 'other' => true, 'post_messages' => true, 'edit_messages' => true,
                'post_stories' => true, 'edit_stories' => true, 'delete_stories' => true);
        }
        $r = array('_' => 'chatAdminRights');
        foreach ((array)$rights as $k => $v) {
            if ($v) $r[$k] = true;
        }
        return $r;
    }

    function chatKind($chat)
    {
        $type = $this->mtproto->getType($chat);
        return in_array($type, array('supergroup', 'channel')) ? 'channel' : ($type == 'chat' ? 'chat' : $type);
    }

    function execChatMember(array $p)
    {
        $api = $this->mtproto;
        $chat = $p['chat'];
        $user = $p['user'] ?? NULL;
        $action = $p['action'];
        $until = (int)($p['until'] ?? 0);
        $kind = $this->chatKind($chat);
        $chat_id = abs((int)$api->getId($chat)); // для обычных групп messages.* принимает положительный chat_id

        if ($kind != 'channel' && $kind != 'chat') throw new Exception('Not a group/channel: ' . $kind);

        switch ($action) {
            case 'ban':
            case 'kick':
                if ($kind == 'channel') {
                    $r = $api->channels->editBanned(array('channel' => $chat, 'participant' => $user,
                        'banned_rights' => $this->bannedRights(array('view_messages' => true), $until)));
                    if (!empty($p['revoke'])) {
                        $api->channels->deleteParticipantHistory(array('channel' => $chat, 'participant' => $user));
                    }
                    if ($action == 'kick') {
                        $r = $api->channels->editBanned(array('channel' => $chat, 'participant' => $user,
                            'banned_rights' => $this->bannedRights(array())));
                    }
                    return $r;
                }
                return $api->messages->deleteChatUser(array('chat_id' => $chat_id, 'user_id' => $user, 'revoke_history' => !empty($p['revoke'])));

            case 'unban':
            case 'unmute':
                if ($kind != 'channel') throw new Exception('Only for supergroups/channels');
                return $api->channels->editBanned(array('channel' => $chat, 'participant' => $user, 'banned_rights' => $this->bannedRights(array())));

            case 'mute':
                if ($kind != 'channel') throw new Exception('Mute works only in supergroups (convert the group in its settings)');
                return $api->channels->editBanned(array('channel' => $chat, 'participant' => $user,
                    'banned_rights' => $this->bannedRights($this->muteRights(), $until)));

            case 'restrict':
                if ($kind != 'channel') throw new Exception('Only for supergroups/channels');
                return $api->channels->editBanned(array('channel' => $chat, 'participant' => $user,
                    'banned_rights' => $this->bannedRights((array)($p['rights'] ?? array()), $until)));

            case 'promote':
                if ($kind == 'channel') {
                    $rights = $this->adminRights($p['rights'] ?? NULL);
                    if ($api->getType($chat) == 'supergroup' && ($p['rights'] ?? NULL) === NULL) {
                        unset($rights['post_messages'], $rights['edit_messages']); // только для каналов
                    }
                    $args = array('channel' => $chat, 'user_id' => $user, 'admin_rights' => $rights);
                    if (($p['rank'] ?? '') !== '') $args['rank'] = (string)$p['rank'];
                    return $api->channels->editAdmin($args);
                }
                return $api->messages->editChatAdmin(array('chat_id' => $chat_id, 'user_id' => $user, 'is_admin' => true));

            case 'demote':
                if ($kind == 'channel') {
                    return $api->channels->editAdmin(array('channel' => $chat, 'user_id' => $user, 'admin_rights' => array('_' => 'chatAdminRights')));
                }
                return $api->messages->editChatAdmin(array('chat_id' => $chat_id, 'user_id' => $user, 'is_admin' => false));

            case 'deleteHistory':
                if ($kind != 'channel') throw new Exception('Only for supergroups/channels');
                return $api->channels->deleteParticipantHistory(array('channel' => $chat, 'participant' => $user));

            case 'invite':
                $users = (array)$user;
                if ($kind == 'channel') {
                    return $api->channels->inviteToChannel(array('channel' => $chat, 'users' => $users));
                }
                $last = NULL;
                foreach ($users as $u) $last = $api->messages->addChatUser(array('chat_id' => $chat_id, 'user_id' => $u, 'fwd_limit' => 100));
                return $last;
        }
        throw new Exception('Unknown chatMember action: ' . $action);
    }

    function execChatEdit(array $p)
    {
        $api = $this->mtproto;
        $chat = $p['chat'] ?? NULL;
        switch ($p['action']) {
            case 'title':
                if ($this->chatKind($chat) == 'channel') return $api->channels->editTitle(array('channel' => $chat, 'title' => (string)$p['value']));
                return $api->messages->editChatTitle(array('chat_id' => abs((int)$api->getId($chat)), 'title' => (string)$p['value']));
            case 'about':
                return $api->messages->editChatAbout(array('peer' => $chat, 'about' => (string)$p['value']));
            case 'photo':
                if ($this->chatKind($chat) == 'channel') {
                    return $api->channels->editPhoto(array('channel' => $chat, 'photo' => array('_' => 'inputChatUploadedPhoto', 'file' => new \danog\MadelineProto\LocalFile($p['value']))));
                }
                return $api->messages->editChatPhoto(array('chat_id' => abs((int)$api->getId($chat)), 'photo' => array('_' => 'inputChatUploadedPhoto', 'file' => new \danog\MadelineProto\LocalFile($p['value']))));
            case 'permissions':
                return $api->messages->editChatDefaultBannedRights(array('peer' => $chat, 'banned_rights' => $this->bannedRights((array)$p['value'])));
            case 'inviteLink':
                $args = array('peer' => $chat);
                if (!empty($p['expire'])) $args['expire_date'] = time() + (int)$p['expire'];
                if (!empty($p['limit'])) $args['usage_limit'] = (int)$p['limit'];
                if (!empty($p['request'])) $args['request_needed'] = true;
                if (($p['title'] ?? '') !== '') $args['title'] = (string)$p['title'];
                return $api->messages->exportChatInvite($args);
            case 'join':
                $v = trim((string)$p['value']);
                if (preg_match('~(?:t\.me/\+|t\.me/joinchat/|tg://join\?invite=)([\w-]+)~i', $v, $m)) {
                    return $api->messages->importChatInvite(array('hash' => $m[1]));
                }
                return $api->channels->joinChannel(array('channel' => $v));
            case 'leave':
                if ($this->chatKind($chat) == 'channel') return $api->channels->leaveChannel(array('channel' => $chat));
                return $api->messages->deleteChatUser(array('chat_id' => abs((int)$api->getId($chat)), 'user_id' => 'me'));
            case 'clearHistory':
                return $api->messages->deleteHistory(array('peer' => $chat, 'max_id' => 0, 'revoke' => !empty($p['revoke']), 'just_clear' => empty($p['revoke'])));
            case 'profile':
                $args = array();
                foreach (array('first_name', 'last_name', 'about') as $k) if (isset($p[$k])) $args[$k] = (string)$p[$k];
                return $api->account->updateProfile($args);
        }
        throw new Exception('Unknown chatEdit action: ' . $p['action']);
    }

    function isRetryable(\Throwable $e)
    {
        $msg = $e->getMessage();
        if (preg_match('/FLOOD_WAIT|FLOOD_PREMIUM_WAIT|Timeout|timed out|Connection|RPC_CALL_FAIL|-500|INTERDC|MTProto is not running|NETWORK/i', $msg)) {
            return true;
        }
        return false;
    }

    function chatAction($action)
    {
        $map = array(
            'typing' => 'sendMessageTypingAction',
            'upload_photo' => 'sendMessageUploadPhotoAction',
            'record_video' => 'sendMessageRecordVideoAction',
            'upload_video' => 'sendMessageUploadVideoAction',
            'record_audio' => 'sendMessageRecordAudioAction',
            'record_voice' => 'sendMessageRecordAudioAction',
            'upload_audio' => 'sendMessageUploadAudioAction',
            'upload_voice' => 'sendMessageUploadAudioAction',
            'upload_document' => 'sendMessageUploadDocumentAction',
            'find_location' => 'sendMessageGeoLocationAction',
            'choose_sticker' => 'sendMessageChooseStickerAction',
            'cancel' => 'sendMessageCancelAction',
        );
        $c = $map[$action] ?? 'sendMessageTypingAction';
        $a = array('_' => $c);
        if (in_array($c, array('sendMessageUploadPhotoAction', 'sendMessageUploadVideoAction', 'sendMessageUploadAudioAction', 'sendMessageUploadDocumentAction'))) {
            $a['progress'] = 0;
        }
        return $a;
    }

    // ------------------------------------------------------------------
    // Описание медиа (сериализуемое в JSON для очереди)
    // ------------------------------------------------------------------
    function mediaPhoto($path, $spoiler = false)
    {
        return array('kind' => 'photo', 'path' => $path, 'spoiler' => (bool)$spoiler);
    }

    function mediaFile($path, $kind = 'document', $extra = array())
    {
        return array_merge(array('kind' => $kind, 'path' => $path), $extra);
    }

    /** Превращает описание медиа в InputMedia MTProto */
    function prepareMedia($m)
    {
        if (!is_array($m)) {
            // file_id Bot API или ссылка — MadelineProto понимает сам
            return $m;
        }
        if (isset($m['_'])) return $m; // уже готовый InputMedia
        $kind = $m['kind'] ?? 'document';
        $path = $m['path'] ?? '';

        if ($kind == 'photo') {
            if (preg_match('#^https?://#i', $path)) return array('_' => 'inputMediaPhotoExternal', 'url' => $path);
            $media = array('_' => 'inputMediaUploadedPhoto', 'file' => new \danog\MadelineProto\LocalFile($path));
            if (!empty($m['spoiler'])) $media['spoiler'] = true;
            return $media;
        }
        if ($kind == 'geo') {
            return array('_' => 'inputMediaGeoPoint', 'geo_point' => array('_' => 'inputGeoPoint', 'lat' => (float)$m['lat'], 'long' => (float)$m['lon']));
        }
        if ($kind == 'venue') {
            return array(
                '_' => 'inputMediaVenue',
                'geo_point' => array('_' => 'inputGeoPoint', 'lat' => (float)$m['lat'], 'long' => (float)$m['lon']),
                'title' => (string)$m['title'], 'address' => (string)$m['address'],
                'provider' => '', 'venue_id' => '', 'venue_type' => '',
            );
        }
        if ($kind == 'dice') {
            return array('_' => 'inputMediaDice', 'emoticon' => $m['emoji'] ?? '🎲');
        }
        if ($kind == 'poll') {
            return $this->preparePoll($m);
        }
        if ($kind == 'sticker' && !is_file($path)) {
            return $path; // file_id стикера
        }
        if (preg_match('#^https?://#i', $path)) {
            return array('_' => 'inputMediaDocumentExternal', 'url' => $path);
        }

        $mime = $m['mime'] ?? '';
        if ($mime == '' && is_file($path) && function_exists('mime_content_type')) $mime = @mime_content_type($path);
        if ($mime == '') $mime = 'application/octet-stream';
        $attributes = array(array('_' => 'documentAttributeFilename', 'file_name' => $m['file_name'] ?? basename($path)));
        $media = array('_' => 'inputMediaUploadedDocument', 'file' => new \danog\MadelineProto\LocalFile($path), 'mime_type' => $mime, 'attributes' => array());

        switch ($kind) {
            case 'video':
                $attributes[] = array('_' => 'documentAttributeVideo', 'supports_streaming' => true,
                    'duration' => (float)($m['duration'] ?? 0), 'w' => (int)($m['width'] ?? 0), 'h' => (int)($m['height'] ?? 0));
                if (strpos($mime, 'video/') !== 0) $media['mime_type'] = 'video/mp4';
                break;
            case 'voice':
                $attributes = array(array('_' => 'documentAttributeAudio', 'voice' => true, 'duration' => (int)($m['duration'] ?? 0)));
                if (strpos($mime, 'audio/') !== 0) $media['mime_type'] = 'audio/ogg';
                break;
            case 'audio':
                $a = array('_' => 'documentAttributeAudio', 'duration' => (int)($m['duration'] ?? 0));
                if (!empty($m['title'])) $a['title'] = $m['title'];
                if (!empty($m['performer'])) $a['performer'] = $m['performer'];
                $attributes[] = $a;
                break;
            case 'sticker':
                $attributes[] = array('_' => 'documentAttributeSticker', 'alt' => $m['emoji'] ?? '', 'stickerset' => array('_' => 'inputStickerSetEmpty'));
                $media['mime_type'] = 'image/webp';
                break;
            default:
                $media['force_file'] = true;
        }
        $media['attributes'] = $attributes;
        return $media;
    }

    function preparePoll($m)
    {
        $answers = array();
        foreach (array_values((array)$m['options']) as $i => $opt) {
            $answers[] = array(
                '_' => 'pollAnswer',
                'text' => array('_' => 'textWithEntities', 'text' => (string)$opt, 'entities' => array()),
                'option' => (string)$i,
            );
        }
        $poll = array(
            '_' => 'poll',
            'id' => 0,
            'hash' => 0,
            'question' => array('_' => 'textWithEntities', 'text' => (string)$m['question'], 'entities' => array()),
            'answers' => $answers,
            'public_voters' => empty($m['is_anonymous']),
            'multiple_choice' => !empty($m['allows_multiple_answers']),
            'quiz' => ($m['type'] ?? 'regular') == 'quiz',
        );
        if (!empty($m['open_period'])) $poll['close_period'] = (int)$m['open_period'];
        if (!empty($m['close_date'])) $poll['close_date'] = (int)$m['close_date'];
        $media = array('_' => 'inputMediaPoll', 'poll' => $poll);
        if ($poll['quiz']) {
            $media['correct_answers'] = array((int)($m['correct_option_id'] ?? 0));
            if (!empty($m['explanation'])) {
                $media['solution'] = (string)$m['explanation'];
                $media['solution_entities'] = array();
            }
        }
        return $media;
    }

    // ------------------------------------------------------------------
    // Публичный API отправки (совместим с Anisan/majordomo-telegram)
    // ------------------------------------------------------------------

    /**
     * Совместимость со старым кодом: sendContent(array Bot API, endpoint).
     */
    function sendContent($content, $endpoint = "sendMessage")
    {
        $peer = $this->normalizePeer($content['chat_id'] ?? '');
        $markup = $content['reply_markup'] ?? NULL;
        $silent = !empty($content['disable_notification']);
        switch ($endpoint) {
            case 'sendMessage':
                return $this->op('sendMessage', array('peer' => $peer, 'text' => $content['text'] ?? '',
                    'parse_mode' => $content['parse_mode'] ?? 'HTML', 'reply_markup' => $markup, 'silent' => $silent,
                    'no_webpage' => !empty($content['disable_web_page_preview']),
                    'reply_to' => $content['reply_to_message_id'] ?? 0));
            case 'editMessageText':
                return $this->editMessage($peer, $content['message_id'], $content['text'], $markup, $content['parse_mode'] ?? 'HTML');
            case 'editMessageCaption':
                return $this->editMessageCaption($peer, $content['message_id'], $content['caption'], $markup, $content['parse_mode'] ?? 'HTML');
            case 'deleteMessage':
                return $this->deleteMessage($peer, $content['message_id']);
            case 'answerCallbackQuery':
                return $this->sendAnswerCallbackQuery($content['callback_query_id'], $content['text'] ?? '', !empty($content['show_alert']));
            case 'sendChatAction':
                return $this->sendAction($peer, $content['action'] ?? 'typing');
            case 'sendDice':
                return $this->sendDice($peer, $content['emoji'] ?? null);
            case 'sendLocation':
                return $this->sendLocation($peer, $content['latitude'], $content['longitude'], $markup);
        }
        $this->warning("sendContent: endpoint '" . $endpoint . "' is not supported, use api()");
        return array('ok' => false, 'description' => 'Endpoint not supported: ' . $endpoint);
    }

    function sendAnswerCallbackQuery($callback_id, $text, $show_alert = false)
    {
        return $this->op('answerCallback', array('query_id' => $callback_id, 'text' => $text, 'alert' => (bool)$show_alert));
    }

    function sendPoll($user_id, $question, $options, $is_anonymous = false, $type = 'regular', $allows_multiple_answers = false, $correct_option_id = 0, $explanation = '', $open_period = 0, $close_date = 0)
    {
        $media = array('kind' => 'poll', 'question' => $question, 'options' => $options, 'is_anonymous' => $is_anonymous,
            'type' => $type, 'allows_multiple_answers' => $allows_multiple_answers, 'correct_option_id' => $correct_option_id,
            'explanation' => $explanation, 'open_period' => $open_period, 'close_date' => $close_date);
        return $this->op('sendMedia', array('peer' => $this->normalizePeer($user_id), 'media' => $media, 'caption' => ''));
    }

    function editMessage($user_id, $message_id, $message, $keyboard = '', $parse_mode = 'HTML')
    {
        return $this->op('editMessage', array('peer' => $this->normalizePeer($user_id), 'id' => $message_id, 'text' => $message,
            'reply_markup' => $keyboard, 'parse_mode' => $parse_mode));
    }

    function editMessageCaption($user_id, $message_id, $caption, $keyboard = '', $parse_mode = 'HTML')
    {
        // В MTProto подпись медиа — это текст сообщения
        return $this->editMessage($user_id, $message_id, $caption, $keyboard, $parse_mode);
    }

    function editImage($user_id, $message_id, $image_path, $message = '', $keyboard = '', $parse_mode = 'HTML')
    {
        return $this->op('editMessage', array('peer' => $this->normalizePeer($user_id), 'id' => $message_id,
            'media' => $this->mediaPhoto($image_path), 'text' => $message, 'reply_markup' => $keyboard, 'parse_mode' => $parse_mode));
    }

    function deleteMessage($user_id, $message_id)
    {
        return $this->op('deleteMessages', array('peer' => $this->normalizePeer($user_id), 'ids' => (array)$message_id));
    }

    // typing, upload_photo, record_video, upload_video, record_voice, upload_voice, upload_document, find_location
    function sendAction($user_id, $action = 'typing')
    {
        return $this->op('setTyping', array('peer' => $this->normalizePeer($user_id), 'action' => $action));
    }

    // ---- Текст
    function sendMessage($user_id, $message, $keyboard = '', $parse_mode = 'HTML', $inline = '', $silent = false, $flags = array())
    {
        // Длинные сообщения MadelineProto делит на части сам
        return $this->op('sendMessage', array(
            'peer' => $this->normalizePeer($user_id),
            'text' => (string)$message,
            'parse_mode' => $parse_mode,
            'reply_markup' => $inline != '' ? $inline : $keyboard,
            'silent' => (bool)$silent,
            'flags' => $flags,
        ));
    }

    function sendMessageTo($where, $message, array $key = NULL, $inline = '', $silent = NULL, $flags = array())
    {
        $res = array('ok' => false, 'description' => 'No users');
        foreach ($this->getUsers($where) as $user) {
            $keyboard = $this->buildKeyboardFor($user, $key);
            $s = ($silent === NULL) ? $user['SILENT'] : $silent;
            $res = $this->sendMessage($this->peerOf($user), $message, $keyboard, 'HTML', $inline, $s, $flags);
        }
        return $res;
    }

    function sendMessageToUser($user_id, $message, $key = NULL, $inline = '', $silent = NULL, $flags = array())
    {
        return $this->sendMessageTo($this->whereUser($user_id), $message, $key, $inline, $silent, $flags);
    }

    function sendMessageToAdmin($message, $key = NULL, $inline = '', $silent = NULL, $flags = array())
    {
        return $this->sendMessageTo("ADMIN=1", $message, $key, $inline, $silent, $flags);
    }

    function sendMessageToAll($message, $key = NULL, $inline = '', $silent = NULL, $flags = array())
    {
        return $this->sendMessageTo("", $message, $key, $inline, $silent, $flags);
    }

    // ---- Общая отправка медиа
    function sendMediaTo($where, $media, $caption = '', array $key = NULL, $inline = '', $silent = NULL, $flags = array())
    {
        $res = array('ok' => false, 'description' => 'No users');
        foreach ($this->getUsers($where) as $user) {
            $keyboard = $this->buildKeyboardFor($user, $key);
            $s = ($silent === NULL) ? $user['SILENT'] : $silent;
            $res = $this->sendMediaRaw($this->peerOf($user), $media, $caption, $keyboard, $inline, $s, $flags);
        }
        return $res;
    }

    function sendMediaRaw($user_id, $media, $caption = '', $keyboard = '', $inline = '', $silent = false, $flags = array())
    {
        return $this->op('sendMedia', array(
            'peer' => $this->normalizePeer($user_id),
            'media' => $media,
            'caption' => (string)$caption,
            'parse_mode' => 'HTML',
            'reply_markup' => $inline != '' ? $inline : $keyboard,
            'silent' => (bool)$silent,
            'flags' => $flags,
        ));
    }

    // ---- Изображения
    function sendImage($user_id, $image_path, $message = '', $keyboard = '', $inline = '', $silent = false, $flags = array())
    {
        return $this->sendMediaRaw($user_id, $this->mediaPhoto($image_path), $message, $keyboard, $inline, $silent, $flags);
    }

    function sendImageTo($where, $image_path, $message = '', array $key = NULL, $inline = '', $silent = NULL, $flags = array())
    {
        return $this->sendMediaTo($where, $this->mediaPhoto($image_path), $message, $key, $inline, $silent, $flags);
    }

    function sendImageToUser($user_id, $image_path, $message = '', $key = NULL, $inline = '', $silent = NULL, $flags = array())
    {
        return $this->sendImageTo($this->whereUser($user_id), $image_path, $message, $key, $inline, $silent, $flags);
    }

    function sendImageToAdmin($image_path, $message = '', $key = NULL, $inline = '', $silent = NULL, $flags = array())
    {
        return $this->sendImageTo("ADMIN=1", $image_path, $message, $key, $inline, $silent, $flags);
    }

    function sendImageToAll($image_path, $message = '', $key = NULL, $inline = '', $silent = NULL, $flags = array())
    {
        return $this->sendImageTo("", $image_path, $message, $key, $inline, $silent, $flags);
    }

    // ---- Видео
    function sendVideo($user_id, $video_path, $message = '', $keyboard = '', $inline = '')
    {
        return $this->sendMediaRaw($user_id, $this->mediaFile($video_path, 'video'), $message, $keyboard, $inline);
    }

    function sendVideoTo($where, $video_path, $message = '', array $key = NULL, $inline = '')
    {
        return $this->sendMediaTo($where, $this->mediaFile($video_path, 'video'), $message, $key, $inline);
    }

    function sendVideoToUser($user_id, $video_path, $message = '', $key = NULL, $inline = '')
    {
        return $this->sendVideoTo($this->whereUser($user_id), $video_path, $message, $key, $inline);
    }

    function sendVideoToAdmin($video_path, $message = '', $key = NULL, $inline = '')
    {
        return $this->sendVideoTo("ADMIN=1", $video_path, $message, $key, $inline);
    }

    function sendVideoToAll($video_path, $message = '', $key = NULL, $inline = '')
    {
        return $this->sendVideoTo("", $video_path, $message, $key, $inline);
    }

    // ---- Альбомы
    function sendAlbum($user_id, $image_paths, $message = '', $keyboard = '')
    {
        $image_paths = array_values((array)$image_paths);
        if (count($image_paths) == 1) return $this->sendImage($user_id, $image_paths[0], $message, $keyboard);
        $items = array();
        foreach (array_slice($image_paths, 0, 10) as $path) {
            $items[] = array('media' => $this->mediaPhoto($path));
        }
        return $this->op('sendMultiMedia', array('peer' => $this->normalizePeer($user_id), 'items' => $items, 'caption' => $message, 'parse_mode' => 'HTML'));
    }

    function sendAlbumTo($where, $image_paths, $message = '', array $key = NULL)
    {
        $res = array('ok' => false, 'description' => 'No users');
        foreach ($this->getUsers($where) as $user) {
            $res = $this->sendAlbum($this->peerOf($user), $image_paths, $message);
        }
        return $res;
    }

    function sendAlbumToUser($user_id, $image_paths, $message = '', $key = NULL)
    {
        return $this->sendAlbumTo($this->whereUser($user_id), $image_paths, $message, $key);
    }

    function sendAlbumToAdmin($image_paths, $message = '', $key = NULL)
    {
        return $this->sendAlbumTo("ADMIN=1", $image_paths, $message, $key);
    }

    function sendAlbumToAll($image_paths, $message = '', $key = NULL)
    {
        return $this->sendAlbumTo("", $image_paths, $message, $key);
    }

    // ---- Файлы (до 2 ГБ, с Premium — до 4 ГБ)
    function sendFile($user_id, $file_path, $message = '', $keyboard = '', $inline = '')
    {
        return $this->sendMediaRaw($user_id, $this->mediaFile($file_path, 'document'), $message, $keyboard, $inline);
    }

    function sendFileTo($where, $file_path, $message = '', array $key = NULL, $inline = '')
    {
        return $this->sendMediaTo($where, $this->mediaFile($file_path, 'document'), $message, $key, $inline);
    }

    function sendFileToUser($user_id, $file_path, $message = '', $key = NULL, $inline = '')
    {
        return $this->sendFileTo($this->whereUser($user_id), $file_path, $message, $key, $inline);
    }

    function sendFileToAdmin($file_path, $message = '', $key = NULL, $inline = '')
    {
        return $this->sendFileTo("ADMIN=1", $file_path, $message, $key, $inline);
    }

    function sendFileToAll($file_path, $message = '', $key = NULL, $inline = '')
    {
        return $this->sendFileTo("", $file_path, $message, $key, $inline);
    }

    // ---- Аудио (новое)
    function sendAudio($user_id, $file_path, $caption = '', $title = '', $performer = '', $keyboard = '', $inline = '')
    {
        return $this->sendMediaRaw($user_id, $this->mediaFile($file_path, 'audio', array('title' => $title, 'performer' => $performer)), $caption, $keyboard, $inline);
    }

    function sendAudioToUser($user_id, $file_path, $caption = '', $title = '', $performer = '', $key = NULL, $inline = '')
    {
        return $this->sendMediaTo($this->whereUser($user_id), $this->mediaFile($file_path, 'audio', array('title' => $title, 'performer' => $performer)), $caption, $key, $inline);
    }

    function sendAudioToAdmin($file_path, $caption = '', $title = '', $performer = '', $key = NULL, $inline = '')
    {
        return $this->sendMediaTo("ADMIN=1", $this->mediaFile($file_path, 'audio', array('title' => $title, 'performer' => $performer)), $caption, $key, $inline);
    }

    function sendAudioToAll($file_path, $caption = '', $title = '', $performer = '', $key = NULL, $inline = '')
    {
        return $this->sendMediaTo("", $this->mediaFile($file_path, 'audio', array('title' => $title, 'performer' => $performer)), $caption, $key, $inline);
    }

    // ---- Стикеры (file_id или путь к .webp)
    function sendSticker($user_id, $sticker, $keyboard = '', $inline = '')
    {
        return $this->sendMediaRaw($user_id, $this->mediaFile($sticker, 'sticker'), '', $keyboard, $inline);
    }

    function sendStickerTo($where, $sticker, array $key = NULL, $inline = '')
    {
        return $this->sendMediaTo($where, $this->mediaFile($sticker, 'sticker'), '', $key, $inline);
    }

    function sendStickerToUser($user_id, $sticker, $key = NULL, $inline = '')
    {
        return $this->sendStickerTo($this->whereUser($user_id), $sticker, $key, $inline);
    }

    function sendStickerToAdmin($sticker, $key = NULL, $inline = '')
    {
        return $this->sendStickerTo("ADMIN=1", $sticker, $key, $inline);
    }

    function sendStickerToAll($sticker, $key = NULL, $inline = '')
    {
        return $this->sendStickerTo("", $sticker, $key, $inline);
    }

    // ---- Геопозиция
    function sendLocation($user_id, $lat, $lon, $keyboard = '', $inline = '')
    {
        return $this->sendMediaRaw($user_id, array('kind' => 'geo', 'lat' => $lat, 'lon' => $lon), '', $keyboard, $inline);
    }

    function sendLocationTo($where, $lat, $lon, array $key = NULL, $inline = '')
    {
        return $this->sendMediaTo($where, array('kind' => 'geo', 'lat' => $lat, 'lon' => $lon), '', $key, $inline);
    }

    function sendLocationToUser($user_id, $lat, $lon, $key = NULL, $inline = '')
    {
        return $this->sendLocationTo($this->whereUser($user_id), $lat, $lon, $key, $inline);
    }

    function sendLocationToAdmin($lat, $lon, $key = NULL, $inline = '')
    {
        return $this->sendLocationTo("ADMIN=1", $lat, $lon, $key, $inline);
    }

    function sendLocationToAll($lat, $lon, $key = NULL, $inline = '')
    {
        return $this->sendLocationTo("", $lat, $lon, $key, $inline);
    }

    // ---- Места
    function sendVenue($user_id, $lat, $lon, $title, $address, $keyboard = '', $inline = '')
    {
        return $this->sendMediaRaw($user_id, array('kind' => 'venue', 'lat' => $lat, 'lon' => $lon, 'title' => $title, 'address' => $address), '', $keyboard, $inline);
    }

    function sendVenueTo($where, $lat, $lon, $title, $address, array $key = NULL, $inline = '')
    {
        return $this->sendMediaTo($where, array('kind' => 'venue', 'lat' => $lat, 'lon' => $lon, 'title' => $title, 'address' => $address), '', $key, $inline);
    }

    function sendVenueToUser($user_id, $lat, $lon, $title, $address, $key = NULL, $inline = '')
    {
        return $this->sendVenueTo($this->whereUser($user_id), $lat, $lon, $title, $address, $key, $inline);
    }

    function sendVenueToAdmin($lat, $lon, $title, $address, $key = NULL, $inline = '')
    {
        return $this->sendVenueTo("ADMIN=1", $lat, $lon, $title, $address, $key, $inline);
    }

    function sendVenueToAll($lat, $lon, $title, $address, $key = NULL, $inline = '')
    {
        return $this->sendVenueTo("", $lat, $lon, $title, $address, $key, $inline);
    }

    // ---- Голосовые
    function sendVoice($user_id, $file_path, $caption = '', $keyboard = '', $inline = '')
    {
        return $this->sendMediaRaw($user_id, $this->mediaFile($file_path, 'voice'), $caption, $keyboard, $inline);
    }

    function sendVoiceTo($where, $file_path, $caption = '', array $key = NULL, $inline = '')
    {
        return $this->sendMediaTo($where, $this->mediaFile($file_path, 'voice'), $caption, $key, $inline);
    }

    function sendVoiceToUser($user_id, $file_path, $caption = '', $key = NULL, $inline = '')
    {
        return $this->sendVoiceTo($this->whereUser($user_id), $file_path, $caption, $key, $inline);
    }

    function sendVoiceToAdmin($file_path, $caption = '', $key = NULL, $inline = '')
    {
        return $this->sendVoiceTo("ADMIN=1", $file_path, $caption, $key, $inline);
    }

    function sendVoiceToAll($file_path, $caption = '', $key = NULL, $inline = '')
    {
        return $this->sendVoiceTo("", $file_path, $caption, $key, $inline);
    }

    function sendDice($user_id, $emoji = null)
    {
        return $this->sendMediaRaw($user_id, array('kind' => 'dice', 'emoji' => $emoji ?: '🎲'));
    }

    // ---- Новые возможности MTProto
    /** Реакция на сообщение: $this->sendReaction($chat_id, $message_id, '👍') */
    function sendReaction($user_id, $message_id, $emoji = '👍', $big = false)
    {
        return $this->op('sendReaction', array('peer' => $this->normalizePeer($user_id), 'msg_id' => $message_id, 'reactions' => (array)$emoji, 'big' => $big));
    }

    function forwardMessages($from_peer, $to_peer, $message_ids, $drop_author = false, $silent = false)
    {
        return $this->op('forwardMessages', array('from_peer' => $this->normalizePeer($from_peer), 'to_peer' => $this->normalizePeer($to_peer),
            'ids' => (array)$message_ids, 'drop_author' => $drop_author, 'silent' => $silent));
    }

    function pinMessage($user_id, $message_id, $unpin = false, $silent = false)
    {
        return $this->op('pinMessage', array('peer' => $this->normalizePeer($user_id), 'id' => $message_id, 'unpin' => $unpin, 'silent' => $silent));
    }

    function readHistory($user_id, $max_id = 0)
    {
        return $this->op('readHistory', array('peer' => $this->normalizePeer($user_id), 'max_id' => $max_id));
    }

    /**
     * Любой метод полного API Telegram.
     * Пример: $this->api('messages.getHistory', ['peer' => '@durov', 'limit' => 10]);
     * Внутри цикла возвращает результат сразу, снаружи — ставит в очередь.
     */
    function api($method, array $params = array(), $log = false)
    {
        return $this->op('api', array('method' => $method, 'params' => $params, 'log' => $log));
    }

    /** Информация о любом пире (только внутри цикла) */
    function getPeerInfo($peer)
    {
        if (!$this->mtproto) return NULL;
        try {
            return $this->mtproto->getInfo($this->normalizePeer($peer));
        } catch (\Throwable $e) {
            $this->debug("getInfo error: " . $e->getMessage());
            return NULL;
        }
    }

    // ---------------- Сторис ----------------
    /**
     * Опубликовать сторис от своего имени ('me') или в канал/группу (нужно право post_stories).
     * $privacy: 'all' | 'contacts' | 'close_friends'; $period: 21600, 43200, 86400, 172800 (сек)
     */
    function sendStory($peer, $file_path, $caption = '', $period = 86400, $pinned = true, $privacy = 'all', $parse_mode = 'HTML')
    {
        return $this->op('sendStory', array('peer' => $this->normalizePeer($peer), 'media' => array('path' => $file_path),
            'caption' => $caption, 'period' => (int)$period, 'pinned' => (bool)$pinned, 'privacy' => $privacy, 'parse_mode' => $parse_mode));
    }

    function deleteStories($peer, $story_ids)
    {
        return $this->op('deleteStories', array('peer' => $this->normalizePeer($peer), 'ids' => (array)$story_ids));
    }

    /** Сколько сторис ещё можно опубликовать (только внутри цикла) */
    function canSendStory($peer)
    {
        return $this->mtproto ? $this->callRaw('stories.canSendStory', array('peer' => $this->normalizePeer($peer))) : NULL;
    }

    // ---------------- Модерация участников ----------------
    private function memberOp($action, $chat, $user, array $extra = array())
    {
        return $this->op('chatMember', array_merge(array('action' => $action, 'chat' => $this->normalizePeer($chat),
            'user' => is_array($user) ? array_map(array($this, 'normalizePeer'), $user) : $this->normalizePeer($user)), $extra));
    }

    /** Забанить (выгнать без права вернуться). $until — unix-время окончания, 0 = навсегда */
    function banUser($chat, $user, $until = 0, $delete_history = false)
    {
        return $this->memberOp('ban', $chat, $user, array('until' => (int)$until, 'revoke' => (bool)$delete_history));
    }

    function unbanUser($chat, $user)
    {
        return $this->memberOp('unban', $chat, $user);
    }

    /** Выгнать из чата (сможет вернуться по ссылке) */
    function kickUser($chat, $user)
    {
        return $this->memberOp('kick', $chat, $user);
    }

    /** Мут: запрет писать на $seconds секунд (0 = навсегда). Только супергруппы */
    function muteUser($chat, $user, $seconds = 3600)
    {
        return $this->memberOp('mute', $chat, $user, array('until' => $seconds > 0 ? time() + (int)$seconds : 0));
    }

    function unmuteUser($chat, $user)
    {
        return $this->memberOp('unmute', $chat, $user);
    }

    /** Точечные ограничения: ['send_media'=>true, 'send_stickers'=>true, ...] (true = запрещено) */
    function restrictUser($chat, $user, array $rights, $until = 0)
    {
        return $this->memberOp('restrict', $chat, $user, array('rights' => $rights, 'until' => (int)$until));
    }

    /** Назначить администратором. $rights = NULL — стандартный модератор, либо массив ChatAdminRights */
    function promoteUser($chat, $user, $rights = NULL, $rank = '')
    {
        return $this->memberOp('promote', $chat, $user, array('rights' => $rights, 'rank' => $rank));
    }

    function demoteUser($chat, $user)
    {
        return $this->memberOp('demote', $chat, $user);
    }

    /** Удалить все сообщения участника в супергруппе */
    function deleteUserMessages($chat, $user)
    {
        return $this->memberOp('deleteHistory', $chat, $user);
    }

    /** Пригласить пользователя(ей) в группу/канал */
    function inviteUsers($chat, $users)
    {
        return $this->memberOp('invite', $chat, (array)$users);
    }

    // ---------------- Управление чатом ----------------
    function setChatTitle($chat, $title)
    {
        return $this->op('chatEdit', array('action' => 'title', 'chat' => $this->normalizePeer($chat), 'value' => $title));
    }

    function setChatDescription($chat, $about)
    {
        return $this->op('chatEdit', array('action' => 'about', 'chat' => $this->normalizePeer($chat), 'value' => $about));
    }

    function setChatPhoto($chat, $file_path)
    {
        return $this->op('chatEdit', array('action' => 'photo', 'chat' => $this->normalizePeer($chat), 'value' => $file_path));
    }

    /** Права всех участников по умолчанию: ['send_media'=>true] — запретить медиа всем */
    function setChatPermissions($chat, array $banned_rights)
    {
        return $this->op('chatEdit', array('action' => 'permissions', 'chat' => $this->normalizePeer($chat), 'value' => $banned_rights));
    }

    /** Создать ссылку-приглашение. $expire — секунд действия, $limit — число использований */
    function createInviteLink($chat, $expire = 0, $limit = 0, $title = '', $request = false)
    {
        return $this->op('chatEdit', array('action' => 'inviteLink', 'chat' => $this->normalizePeer($chat),
            'expire' => (int)$expire, 'limit' => (int)$limit, 'title' => $title, 'request' => (bool)$request));
    }

    /** Вступить: @username, ссылка t.me/+hash или t.me/joinchat/hash */
    function joinChat($link)
    {
        return $this->op('chatEdit', array('action' => 'join', 'value' => $link));
    }

    function leaveChat($chat)
    {
        return $this->op('chatEdit', array('action' => 'leave', 'chat' => $this->normalizePeer($chat)));
    }

    /** Очистить историю диалога ($for_all = удалить у обоих, где возможно) */
    function clearHistory($chat, $for_all = false)
    {
        return $this->op('chatEdit', array('action' => 'clearHistory', 'chat' => $this->normalizePeer($chat), 'revoke' => (bool)$for_all));
    }

    /** Изменить имя/описание своего аккаунта (для бота — только через @BotFather) */
    function setProfile($first_name = NULL, $last_name = NULL, $about = NULL)
    {
        $p = array('action' => 'profile');
        if ($first_name !== NULL) $p['first_name'] = $first_name;
        if ($last_name !== NULL) $p['last_name'] = $last_name;
        if ($about !== NULL) $p['about'] = $about;
        return $this->op('chatEdit', $p);
    }

    // ---------------- Чтение (только внутри цикла: события/команды) ----------------
    /** Последние сообщения чата/канала */
    function getHistory($peer, $limit = 20, $offset_id = 0)
    {
        if (!$this->mtproto) return NULL;
        return $this->callRaw('messages.getHistory', array('peer' => $this->normalizePeer($peer), 'limit' => (int)$limit,
            'offset_id' => (int)$offset_id, 'offset_date' => 0, 'add_offset' => 0, 'max_id' => 0, 'min_id' => 0, 'hash' => 0));
    }

    /** Поиск сообщений в чате */
    function searchMessages($peer, $query, $limit = 20)
    {
        if (!$this->mtproto) return NULL;
        return $this->callRaw('messages.search', array('peer' => $this->normalizePeer($peer), 'q' => (string)$query,
            'filter' => array('_' => 'inputMessagesFilterEmpty'), 'min_date' => 0, 'max_date' => 0, 'offset_id' => 0,
            'add_offset' => 0, 'limit' => (int)$limit, 'max_id' => 0, 'min_id' => 0, 'hash' => 0));
    }

    /** Участники группы/канала (getPwrChat MadelineProto: ['participants'=>[...]]) */
    function getChatMembers($chat)
    {
        if (!$this->mtproto) return NULL;
        try {
            return $this->mtproto->getPwrChat($this->normalizePeer($chat), true);
        } catch (\Throwable $e) {
            $this->warning("getPwrChat error: " . $e->getMessage());
            return NULL;
        }
    }

    /** Полная информация о пользователе/чате (о себе, число участников, закреп и т.п.) */
    function getFullInfo($peer)
    {
        if (!$this->mtproto) return NULL;
        try {
            return $this->mtproto->getFullInfo($this->normalizePeer($peer));
        } catch (\Throwable $e) {
            $this->debug("getFullInfo error: " . $e->getMessage());
            return NULL;
        }
    }

    function getMe()
    {
        if ($this->mtproto) {
            try {
                return $this->mtproto->getSelf();
            } catch (\Throwable $e) {
            }
        }
        $auth = $this->getAuth();
        return array('id' => $auth['ME_ID'] ?? '', 'first_name' => $auth['ME_NAME'] ?? '', 'username' => $auth['ME_USERNAME'] ?? '', 'bot' => (bool)($auth['ME_IS_BOT'] ?? false));
    }

    // ------------------------------------------------------------------
    // Работа внутри цикла
    // ------------------------------------------------------------------

    /** Вызывается из TgmEventHandler::onStart() */
    function attachApi($api)
    {
        $this->mtproto = $api;
    }

    function onMtprotoStart()
    {
        $this->getConfig();
        $this->protectSessionDir();
        $self = array();
        try {
            $self = $this->mtproto->getSelf();
        } catch (\Throwable $e) {
            $this->warning("getSelf error: " . $e->getMessage());
        }
        if (is_array($self) && isset($self['id'])) {
            $name = trim(($self['first_name'] ?? '') . ' ' . ($self['last_name'] ?? ''));
            $this->setAuth(array(
                'STATE' => 'logged_in', 'MESSAGE' => '',
                'ME_ID' => $self['id'], 'ME_NAME' => $name,
                'ME_USERNAME' => $self['username'] ?? '', 'ME_IS_BOT' => !empty($self['bot']) ? 1 : 0,
                'ME_PHONE' => $self['phone'] ?? '',
            ));
            $this->warning("Logged in as " . $name . " @" . ($self['username'] ?? '') . " (" . $self['id'] . ")" . (!empty($self['bot']) ? " [bot]" : " [user]"));
            $this->downloadAvatar($self['id']);
        }
        // обновить сведения о пользователях
        foreach ($this->getUsers("") as $user) $this->updateInfo($user);
        // незавершённые после сбоя операции вернуть в очередь
        SQLExec("UPDATE tgm_queue SET STATUS=0 WHERE STATUS=3");
        $this->runEvents(self::EVENT_START, array('me' => $self));
    }

    function downloadAvatar($peer)
    {
        try {
            $photo = $this->mtproto->getPropicInfo($peer);
            if ($photo) {
                $dir = $this->getCachePath();
                $this->ensureDir($dir);
                $photo->downloadToFile($dir . DIRECTORY_SEPARATOR . $peer . '.jpg');
            }
        } catch (\Throwable $e) {
            $this->debug("Avatar error for " . $peer . ": " . $e->getMessage());
        }
    }

    function updateInfo($user)
    {
        if (!$this->mtproto) {
            $this->enqueue('updateUsersInfo', array());
            return;
        }
        $peer = $this->peerOf($user);
        $info = $this->getPeerInfo($peer);
        if (!is_array($info)) return;
        $old_user_name = $user["NAME"];
        if (isset($info['User'])) {
            $user["NAME"] = trim(($info['User']['first_name'] ?? '') . ' ' . ($info['User']['last_name'] ?? ''));
        } elseif (isset($info['Chat'])) {
            $user["NAME"] = $info['Chat']['title'] ?? '';
        }
        if ($user["NAME"] == '' && $old_user_name != '') $user['NAME'] = $old_user_name;
        if (($user['USER_ID'] === '0' || $user['USER_ID'] === '') && isset($info['bot_api_id'])) {
            $user['USER_ID'] = $info['bot_api_id'];
        }
        SQLUpdate("tgm_user", $user);
        if (isset($info['bot_api_id'])) $this->downloadAvatar($info['bot_api_id']);
    }

    /**
     * Периодическая задача цикла (раз в секунду из TgmEventHandler).
     */
    function processCycle()
    {
        if (time() - $this->latest_heartbeat >= 30) {
            $this->latest_heartbeat = time();
            setGlobal('cycle_telegram_mtprotoRun', time(), 1);
            $this->getConfig();
        }

        // команды управления циклом
        $control = gg('cycle_telegram_mtprotoControl');
        if ($control == 'stop' || $control == 'restart' || file_exists(ROOT . 'reboot')) {
            setGlobal('cycle_telegram_mtprotoControl', '');
            $this->warning("Cycle " . ($control ?: 'reboot') . " requested");
            return -1;
        }
        $auth = $this->getAuth();
        if ($auth['ACTION'] != '') {
            // logout/reset/повторный вход выполняет цикл при перезапуске
            return -1;
        }

        $this->processQueue();

        if (time() - $this->latest_cleanup >= 3600) {
            $this->latest_cleanup = time();
            $day = (int)$this->config['TGM_HISTORY_DAYS'];
            if ($day < 1) $day = 7;
            SQLExec("DELETE FROM tgm_history WHERE CREATED < NOW() - INTERVAL " . $day . " DAY");
            SQLExec("DELETE FROM tgm_queue WHERE STATUS=1 AND CREATED < NOW() - INTERVAL 1 DAY");
        }
        return 0;
    }

    function processQueue()
    {
        $limit = (int)$this->config['TGM_QUEUE_BATCH'];
        if ($limit < 1) $limit = 20;
        $max_retry = (int)$this->config['TGM_MAX_RETRY'];
        if ($max_retry < 1) $max_retry = 5;
        $rows = SQLSelect("SELECT * FROM tgm_queue WHERE STATUS=0 ORDER BY ID LIMIT " . $limit);
        foreach ($rows as $row) {
            $row['STATUS'] = self::Q_PROCESSING;
            $row['TRIES'] = (int)$row['TRIES'] + 1;
            SQLUpdate('tgm_queue', $row);
            $params = json_decode($row['PARAMS'], true);
            if (!is_array($params)) $params = array();
            $res = $this->executeOp($row['METHOD'], $params, true);
            if ($res['ok']) {
                $row['STATUS'] = self::Q_SENT;
                if (($row['METHOD'] ?? '') === 'api') {
                    $apiResult = $res['result'] ?? null;
                    $encoded = json_encode($apiResult, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
                    $row['RESULT'] = ($encoded !== false) ? mb_substr($encoded, 0, 60000) : 'JSON encode error';
                } else {
                    $row['RESULT'] = isset($res['message_id']) ? 'message_id=' . $res['message_id'] : 'ok';
                }
                $row['SENT'] = date('Y-m-d H:i:s');
            } else {
                $row['RESULT'] = mb_substr($res['description'] ?? 'error', 0, 1000);
                if (!empty($res['retryable']) && $row['TRIES'] < $max_retry) {
                    $row['STATUS'] = self::Q_NEW; // повтор в следующий проход
                } else {
                    $row['STATUS'] = self::Q_ERROR;
                }
            }
            SQLUpdate('tgm_queue', $row);
        }
    }

    // ------------------------------------------------------------------
    // Обработка входящих обновлений
    // ------------------------------------------------------------------

    /** Точка входа из TgmEventHandler */
    function processUpdate(array $update)
    {
        try {
            $type = $update['_'] ?? '';
            switch ($type) {
                case 'updateNewMessage':
                case 'updateNewChannelMessage':
                    $this->processMessage($update, false);
                    break;
                case 'updateEditMessage':
                case 'updateEditChannelMessage':
                    $this->processMessage($update, true);
                    break;
                case 'updateBotCallbackQuery':
                    $this->processCallback($update);
                    break;
                case 'updateMessagePollVote':
                    $this->processPollVote($update);
                    break;
                default:
                    $this->processRaw($update);
            }
        } catch (\Throwable $e) {
            registerError('telegram_mtproto', 'processUpdate: ' . $e->getMessage());
            $this->warning("processUpdate exception: " . $e->getMessage() . " " . $e->getFile() . ":" . $e->getLine());
        }
    }

    function processRaw(array $update)
    {
        $events = SQLSelect("SELECT * FROM tgm_event WHERE TYPE_EVENT=" . self::EVENT_RAW . " and ENABLE=1;");
        if (!$events) return;
        $update_type = $update['_'] ?? '';
        $this->runEventList($events, compact('update', 'update_type'));
    }

    /** Совместимый с Bot API вид сообщения для старого кода событий ($data['message'][...]) */
    function toBotApi(array $update)
    {
        try {
            $msg = $this->mtproto->MTProtoToBotAPI($update);
            return $this->toPlain($msg);
        } catch (\Throwable $e) {
            $this->debug("MTProtoToBotAPI: " . $e->getMessage());
            return array();
        }
    }

    function senderInfo($peer_id)
    {
        $r = array('id' => $peer_id, 'username' => '', 'fullname' => '', 'type' => '');
        $info = $this->getPeerInfo($peer_id);
        if (is_array($info)) {
            $r['type'] = $info['type'] ?? '';
            if (isset($info['User'])) {
                $r['username'] = $info['User']['username'] ?? '';
                $r['fullname'] = trim(($info['User']['first_name'] ?? '') . ' ' . ($info['User']['last_name'] ?? ''));
            } elseif (isset($info['Chat'])) {
                $r['username'] = $info['Chat']['username'] ?? '';
                $r['fullname'] = $info['Chat']['title'] ?? '';
            }
        }
        return $r;
    }

    function findUser($chat_id)
    {
        return SQLSelectOne("SELECT * FROM tgm_user WHERE USER_ID='" . DBSafe($chat_id) . "'");
    }

    function processMessage(array $update, $edited = false)
    {
        $skip = false;
        $message = $update['message'] ?? array();
        if (($message['_'] ?? '') == 'messageEmpty') return;
        if (!empty($message['out'])) return; // свои исходящие (режим user)

        $api = $this->mtproto;
        $chat_id = $api->getId($message['peer_id']);
        $from_id = isset($message['from_id']) ? $api->getId($message['from_id']) : $chat_id;
        $message_id = $message['id'] ?? 0;
        $is_group = $chat_id < 0;

        if ($is_group && $this->config['TGM_IGNORE_GROUPS'] && !$this->findUser($chat_id)) {
            return;
        }

        // Bot API-совместимый массив для старых сценариев
        $bot = $this->toBotApi($update);
        $data = array('update_id' => $update['pts'] ?? 0, ($edited ? 'edited_message' : 'message') => $bot, 'mtproto' => $this->toPlain($update));

        $this->saveData(array('direction' => 0, 'user_id' => $chat_id, 'update' => $update, 'bot' => $bot), 0);
        $this->debug($data);

        $text = (string)($message['message'] ?? '');
        $sender = $this->senderInfo($from_id);
        $username = $sender['username'];
        $fullname = $sender['fullname'];

        $me = $this->getMe();
        $bot_name = is_array($me) ? ($me['username'] ?? '') : '';

        $user = $this->findUser($chat_id);
        // Упоминание бота в группе: ищем отправителя как пользователя
        if ($is_group && $bot_name != '' && strpos($text, '@' . $bot_name) === 0) {
            $text = trim(substr($text, strlen('@' . $bot_name)));
            $source_user = $this->findUser($from_id);
            if (isset($source_user['ID'])) $user = $source_user;
        }

        // Регистрация по /start
        if ($this->config['TGM_REG_USER'] && !$edited && ($text == "/start" || ($bot_name != '' && $text == "/start@" . $bot_name))) {
            if (!isset($user['ID'])) {
                $user = array('USER_ID' => $chat_id, 'NAME' => $fullname, 'CREATED' => date('Y-m-d H:i:s'));
                $user['ID'] = SQLInsert('tgm_user', $user);
                $this->warning("Added new user: " . $username . " - " . $chat_id);
            }
            $this->sendMessage($chat_id, "Вы зарегистрированы! Обратитесь к администратору для получения доступа к функциям.");
            $this->updateInfo($user);
            return;
        }

        if (!isset($user['ID'])) {
            if (!$this->config['TGM_IGNORE_UNKNOWN']) {
                if (!$is_group && method_exists($this, 'sendnotification')) {
                    $this->sendnotification('Незарегистрированный пользователь: @' . $username . ' (' . $chat_id . ')', 'danger');
                }
                $this->warning("Unknow user: " . $chat_id . "; Message: " . $text);
            }
            return;
        }

        if ($user['ADMIN'] != 1 && $user['HISTORY'] != 1 && $user['CMD'] != 1 && $user['PATTERNS'] != 1 && $user['DOWNLOAD'] != 1 && $user['PLAY'] != 1) {
            $this->warning("WARNING!!! Permission denied!! User: " . $chat_id . "; Message: " . $text);
            $this->sendMessage($chat_id, "Обратитесь к администратору для получения доступа к функциям!");
            return;
        }

        $vars = compact('update', 'message', 'data', 'chat_id', 'from_id', 'message_id', 'text', 'username', 'fullname', 'user', 'edited');

        if ($edited) {
            if ($user['CMD'] == 1) $this->runEvents(self::EVENT_EDIT, $vars);
            return;
        }

        $media = $message['media'] ?? NULL;
        $media_type = $media['_'] ?? '';

        // Геопозиция
        if (in_array($media_type, array('messageMediaGeo', 'messageMediaGeoLive', 'messageMediaVenue'))) {
            $geo = $media['geo'] ?? array();
            $latitude = $geo['lat'] ?? 0;
            $longitude = $geo['long'] ?? 0;
            $accuracy = $geo['accuracy_radius'] ?? 0;
            $location = array('latitude' => $latitude, 'longitude' => $longitude, 'horizontal_accuracy' => $accuracy);
            $this->info("Get location from " . $chat_id . " - " . $latitude . "," . $longitude);
            if ($user['MEMBER_ID']) {
                $userObj = SQLSelectOne("SELECT * FROM users WHERE ID = '" . (int)$user['MEMBER_ID'] . "'");
                if (!empty($userObj['LINKED_OBJECT'])) {
                    setGlobal($userObj['LINKED_OBJECT'] . '.Coordinates', $latitude . ',' . $longitude);
                    setGlobal($userObj['LINKED_OBJECT'] . '.CoordinatesUpdated', date('H:i'));
                    setGlobal($userObj['LINKED_OBJECT'] . '.CoordinatesUpdatedTimestamp', time());
                }
                if (isModuleInstalled('app_gpstrack')) {
                    getURLBackground('http://localhost/gps.php?latitude=' . urlencode($latitude) . '&longitude=' . urlencode($longitude) . '&accuracy=' . urlencode($accuracy) . '&deviceid=' . urlencode('telegram' . $chat_id));
                }
            }
            $this->runEvents(self::EVENT_LOCATION, $vars + compact('latitude', 'longitude', 'accuracy', 'location'));
            return;
        }

        // Файлы
        if ($media && $user['DOWNLOAD'] == 1) {
            list($type, $sub) = $this->detectMediaType($media);
            if ($type) {
                $file_path = '';
                $sticker_id = '';
                if ($type == self::EVENT_STICKER) {
                    $sticker_id = $bot['sticker']['file_id'] ?? '';
                }
                try {
                    $file_path = $this->downloadMedia($message, $chat_id, $type, $sub);
                } catch (\Throwable $e) {
                    $this->warning("Download error: " . $e->getMessage());
                }
                if ($type == self::EVENT_VOICE && $file_path && $user['PLAY'] == 1) {
                    $this->info("Play voice from " . $chat_id . " - " . $file_path);
                    @touch($file_path);
                    if ($this->config['TGM_PLAYER'] == 2) {
                        playMedia($file_path, 'localhost', true);
                    } else {
                        playSound($file_path, 1, 0);
                    }
                }
                if ($file_path || $sticker_id) {
                    $skip = $this->runEvents($type, $vars + compact('file_path', 'sticker_id', 'media', 'type'));
                }
            }
        }

        $this->info($chat_id . " (" . $username . ", " . $fullname . ")=" . $text);

        if ($user['CMD'] == 1) {
            if ($this->runEvents(self::EVENT_TEXT, $vars)) {
                $this->info("Skip next processing message");
                return;
            }
        }
        if ($skip || $text == "") return;

        if ($user['CMD'] == 1) {
            $cmd = $this->findCommand($user, $text);
            if (isset($cmd['ID'])) {
                $this->info("Find command - " . $cmd['TITLE']);
                if ($cmd['CODE']) {
                    $this->runCommandCode($cmd, $user, $chat_id, $text, $vars);
                    return;
                }
            } else {
                $this->info("Command not found");
            }
        }
        if ($user['PATTERNS'] == 1) {
            say(htmlspecialchars($text), 0, $user['MEMBER_ID'], 'telegram_mtproto' . $user['ID']);
        }
    }

    function findCommand($user, $text)
    {
        $access = "(ACCESS=3 OR ((select count(*) from tgm_user_cmd where tgm_user_cmd.USER_ID=" . (int)$user['ID'] . " and tgm_cmd.ID=tgm_user_cmd.CMD_ID)>0 and ACCESS>0))";
        $cmd = SQLSelectOne("SELECT * FROM tgm_cmd where tgm_cmd.TITLE='" . DBSafe($text) . "' and " . $access);
        if (!isset($cmd['ID'])) {
            $command = explode(' ', $text)[0];
            $cmd = SQLSelectOne("SELECT * FROM tgm_cmd where LOWER(tgm_cmd.TITLE) = '" . DBSafe(mb_strtolower($command, "UTF-8")) . "' and " . $access);
        }
        return $cmd;
    }

    function runCommandCode($cmd, $user, $chat_id, $text, $vars = array())
    {
        $this->info("Execute user`s code command");
        extract($vars, EXTR_SKIP);
        try {
            $success = eval($cmd['CODE']);
            $this->info("Command:" . $text . " Result:" . (is_scalar($success) ? $success : json_encode($success)));
            if ($success !== false && $success !== null && $success !== '') {
                $this->sendMessage($chat_id, $success, $this->getKeyb($user));
            }
        } catch (\Throwable $e) {
            registerError('telegram_mtproto', sprintf('Exception in "%s" command: %s', $text, $e->getMessage()));
            $this->sendMessage($chat_id, "Ошибка выполнения кода команды " . $text, $this->getKeyb($user));
        }
    }

    function execCommand($chat_id, $command)
    {
        $user = $this->findUser($chat_id);
        if (!isset($user['ID'])) return;
        $cmd = SQLSelectOne("SELECT tgm_cmd.* FROM tgm_cmd LEFT JOIN tgm_user_cmd on tgm_cmd.ID=tgm_user_cmd.CMD_ID where (ACCESS=3 OR (tgm_user_cmd.USER_ID=" . (int)$user['ID'] . " and ACCESS>0)) and '" . DBSafe($command) . "' LIKE CONCAT(TITLE,'%');");
        if (isset($cmd['ID']) && $cmd['CODE']) {
            $this->info("execCommand => " . $cmd['TITLE']);
            $this->runCommandCode($cmd, $user, $chat_id, $command);
        }
    }

    function processCallback(array $update)
    {
        $api = $this->mtproto;
        $chat_id = $api->getId($update['peer']);
        $callback_chat_id = $update['user_id'];
        $callback_id = $update['query_id'];
        $callback = (string)($update['data'] ?? '');
        $message_id = $update['msg_id'];
        $sender = $this->senderInfo($callback_chat_id);
        $callback_username = $username = $sender['username'];
        $callback_fullname = $fullname = $sender['fullname'];

        $this->saveData(array('direction' => 0, 'user_id' => $callback_chat_id, 'type' => 9, 'message' => $callback, 'update' => $update), 0);

        $user = $this->findUser($chat_id);
        if (!isset($user['ID'])) $user = $this->findUser($callback_chat_id);
        if (!isset($user['ID']) || $user['CMD'] != 1) {
            $this->warning("Callback from unknown/denied user " . $callback_chat_id);
            return;
        }
        $text = $callback;
        $data = array('callback_query' => array('id' => $callback_id, 'data' => $callback,
            'from' => array('id' => $callback_chat_id, 'username' => $username),
            'message' => array('message_id' => $message_id, 'chat' => array('id' => $chat_id))), 'mtproto' => $this->toPlain($update));
        $cbm = $data['callback_query']['message'];
        $this->runEvents(self::EVENT_CALLBACK, compact('update', 'data', 'chat_id', 'username', 'fullname', 'callback',
            'callback_id', 'callback_chat_id', 'callback_username', 'callback_fullname', 'message_id', 'cbm', 'text', 'user'));
    }

    function processPollVote(array $update)
    {
        $api = $this->mtproto;
        $chat_id = $api->getId($update['peer']);
        $poll_id = $update['poll_id'];
        $option_ids = array();
        foreach ((array)$update['options'] as $opt) $option_ids[] = is_numeric($opt) ? (int)$opt : $opt;
        $sender = $this->senderInfo($chat_id);
        $username = $sender['username'];
        $fullname = $sender['fullname'];
        $poll_answer = array('poll_id' => $poll_id, 'option_ids' => $option_ids, 'user' => array('id' => $chat_id, 'username' => $username));
        $data = array('poll_answer' => $poll_answer, 'mtproto' => $this->toPlain($update));
        $this->info("Poll answer - ID_poll:" . $poll_id . "; User: " . $username . '(' . $chat_id . ')');
        $this->runEvents(self::EVENT_POLL_ANSWER, compact('update', 'data', 'chat_id', 'username', 'fullname', 'poll_id', 'option_ids', 'poll_answer'));
    }

    /**
     * Выполняет все включённые события указанного типа.
     * Возвращает true, если какое-то событие установило $skip = true.
     */
    function runEvents($type, array $vars = array())
    {
        $events = SQLSelect("SELECT * FROM tgm_event WHERE TYPE_EVENT=" . (int)$type . " and ENABLE=1;");
        return $this->runEventList($events, $vars);
    }

    function runEventList($events, array $vars)
    {
        $skip = false;
        foreach ($events as $event) {
            if (!$event['CODE']) continue;
            $this->info("Execute code event " . $event['TITLE']);
            extract($vars, EXTR_SKIP);
            try {
                eval($event['CODE']);
            } catch (\Throwable $e) {
                registerError('telegram_mtproto', sprintf('Exception in event "%s": %s', $event['TITLE'], $e->getMessage()));
            }
            if ($skip) {
                $this->info("Skip next processing events");
                break;
            }
        }
        return $skip;
    }

    /** [тип события, подтип] по MessageMedia */
    function detectMediaType($media)
    {
        $t = $media['_'] ?? '';
        if ($t == 'messageMediaPhoto') return array(self::EVENT_IMAGE, 'photo');
        if ($t == 'messageMediaDocument' && isset($media['document']['attributes'])) {
            $kind = self::EVENT_DOCUMENT;
            $sub = 'document';
            foreach ($media['document']['attributes'] as $attr) {
                switch ($attr['_']) {
                    case 'documentAttributeSticker':
                        return array(self::EVENT_STICKER, 'sticker');
                    case 'documentAttributeAudio':
                        if (!empty($attr['voice'])) return array(self::EVENT_VOICE, 'voice');
                        $kind = self::EVENT_AUDIO;
                        $sub = 'audio';
                        break;
                    case 'documentAttributeVideo':
                        if (!empty($attr['round_message'])) return array(self::EVENT_VIDEO, 'video_note');
                        $kind = self::EVENT_VIDEO;
                        $sub = 'video';
                        break;
                    case 'documentAttributeAnimated':
                        $kind = self::EVENT_VIDEO;
                        $sub = 'animation';
                        break;
                }
            }
            return array($kind, $sub);
        }
        return array(0, '');
    }

    /** Скачивает медиа без лимита 20 МБ Bot API */
    function downloadMedia($message, $chat_id, $type, $sub)
    {
        $storage = $this->config['TGM_STORAGE'];
        if ($storage == '') $storage = ROOT . 'cms' . DIRECTORY_SEPARATOR . 'telegram_mtproto_files';
        $storage = rtrim($storage, '/\\') . DIRECTORY_SEPARATOR;
        $dir = ($type == self::EVENT_STICKER) ? $storage . 'stickers' : $storage . $chat_id . DIRECTORY_SEPARATOR . $sub;
        $this->ensureDir($dir);

        $info = $this->mtproto->getDownloadInfo($message);
        $name = ($info['name'] ?? '') != '' ? $info['name'] : ($sub . '_' . $message['id']);
        $ext = $info['ext'] ?? '';
        $name = preg_replace('#[\\\\/:*?"<>|]#', '_', $name);

        // для аудио: исполнитель-название
        if ($type == self::EVENT_AUDIO && isset($message['media']['document']['attributes'])) {
            foreach ($message['media']['document']['attributes'] as $a) {
                if ($a['_'] == 'documentAttributeAudio' && !empty($a['title'])) {
                    $name = (!empty($a['performer']) ? $a['performer'] . '-' : '') . $a['title'];
                    $name = preg_replace('#[\\\\/:*?"<>|]#', '_', $name);
                }
            }
        }
        $file_path = $dir . DIRECTORY_SEPARATOR . $name . $ext;
        if (file_exists($file_path) && $type != self::EVENT_STICKER) {
            $file_path = $dir . DIRECTORY_SEPARATOR . $message['id'] . '_' . $name . $ext;
        }
        if ($type == self::EVENT_STICKER && file_exists($file_path)) return $file_path;
        $this->info("Download " . $sub . " from " . $chat_id . " -> " . $file_path);
        return $this->mtproto->downloadToFile($message, $file_path);
    }

    // ------------------------------------------------------------------
    // История
    // ------------------------------------------------------------------
    function normalizeOutgoing($op, $p, $res)
    {
        $d = array('user_id' => $p['peer'] ?? ($p['to_peer'] ?? 0), 'op' => $op, 'content' => $p);
        $d['type'] = 1;
        $d['message'] = $p['text'] ?? ($p['caption'] ?? '');
        if ($op == 'sendMedia' || $op == 'sendMultiMedia') {
            $m = $p['media'] ?? ($p['items'][0]['media'] ?? array());
            $kind = is_array($m) ? ($m['kind'] ?? '') : 'sticker';
            $map = array('photo' => 2, 'voice' => 3, 'audio' => 4, 'video' => 5, 'document' => 6, 'sticker' => 7, 'geo' => 8, 'venue' => 8, 'poll' => 10);
            $d['type'] = $map[$kind] ?? 0;
            if (is_array($m) && isset($m['path'])) $d['message'] = trim($d['message'] . ' [' . basename($m['path']) . ']');
            if ($kind == 'venue') $d['message'] = $m['title'] . ' ' . $m['address'];
            if ($kind == 'poll') $d['message'] = $m['question'];
        }
        if ($op == 'api') $d['message'] = 'API: ' . $p['method'];
        if ($op == 'sendStory') { $d['type'] = 2; $d['message'] = 'Story: ' . basename($p['media']['path'] ?? '') . (($p['caption'] ?? '') != '' ? ' ' . $p['caption'] : ''); }
        if ($op == 'chatMember') $d['message'] = 'Chat ' . $p['action'] . ': ' . json_encode($p['user'] ?? '');
        if ($op == 'chatEdit') $d['message'] = 'Chat ' . $p['action'];
        if ($op == 'chatMember' || $op == 'chatEdit') $d['user_id'] = $p['chat'] ?? 0;
        if (!$res['ok']) {
            $d['message'] = 'Error: ' . ($res['error_code'] ?? '') . ' - ' . ($res['description'] ?? '') . ($d['message'] != '' ? ' | ' . $d['message'] : '');
        }
        $d['result'] = array('ok' => $res['ok'], 'message_id' => $res['message_id'] ?? null, 'description' => $res['description'] ?? null);
        return $d;
    }

    /**
     * $direction: 0 - входящее, 1 - отправлено, 2 - ошибка отправки, 5 - ошибка цикла
     */
    function saveData($data, $direction)
    {
        if ($this->config['TGM_HISTORY_ONLY_ERRORS'] && $direction < 2) return;
        $rec = array(
            'DIRECTION' => $direction,
            'USER_ID' => (string)($data['user_id'] ?? 0),
            'CREATED' => date("Y-m-d H:i:s"),
            'TYPE' => (int)($data['type'] ?? 0),
            'MESSAGE' => (string)($data['message'] ?? ''),
        );
        if ($direction == 0 && isset($data['update']['message'])) {
            $m = $data['update']['message'];
            $rec['MESSAGE'] = (string)($m['message'] ?? '');
            $rec['TYPE'] = $rec['MESSAGE'] !== '' ? 1 : 0;
            if (isset($m['media'])) {
                if ($this->mtproto) {
                    list($t,) = $this->detectMediaType($m['media']);
                    if ($t) $rec['TYPE'] = $t;
                }
                $mt = $m['media']['_'] ?? '';
                if (in_array($mt, array('messageMediaGeo', 'messageMediaGeoLive'))) $rec['TYPE'] = 8;
                if ($mt == 'messageMediaVenue') {
                    $rec['TYPE'] = 8;
                    $rec['MESSAGE'] = ($m['media']['title'] ?? '') . ' ' . ($m['media']['address'] ?? '');
                }
                if ($rec['TYPE'] == 7 && isset($data['bot']['sticker'])) {
                    $rec['MESSAGE'] = ($data['bot']['sticker']['set_name'] ?? '') . ' ' . ($data['bot']['sticker']['emoji'] ?? '');
                }
            }
        }
        $raw = $this->toPlain($data);
        if ($this->config['TGM_SAVE_UNICODE'] == '1') {
            $rec["RAW"] = json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        } else {
            $rec["MESSAGE"] = $this->utf8_4byte_to_2byte($rec["MESSAGE"]);
            $rec["RAW"] = json_encode($raw, JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        if (strlen($rec['RAW']) > 60000) $rec['RAW'] = substr($rec['RAW'], 0, 60000);
        try {
            SQLInsert("tgm_history", $rec);
        } catch (\Throwable $e) {
            registerError('telegram_mtproto', 'saveData: ' . $e->getMessage());
        }
    }

    function utf8_4byte_to_2byte($string)
    {
        // 4-байтные символы (emoji) не помещаются в utf8 (3 байта) — заменяем на '?'
        return preg_replace('/[\xF0-\xF7][\x80-\xBF]{3}/', '?', (string)$string);
    }

    // ------------------------------------------------------------------
    // FrontEnd
    // ------------------------------------------------------------------
    function usual(&$out)
    {
        if ($this->ajax) {
            global $op;
            if ($op == 'get_raw') {
                header("HTTP/1.0: 200 OK\n");
                header('Content-Type: text/html; charset=utf-8');
                $rec = SQLSelectOne("select * from tgm_history where ID=" . (int)$_GET['id']);
                echo $rec['RAW'] ?? '';
                exit;
            }
        }
        $this->admin($out);
    }

    function processSubscription($event, &$details)
    {
        $this->getConfig();
        $this->debug("event=" . $event . " details=" . json_encode($details));
        if ($event == 'SAY' || $event == 'SAYTO' || $event == 'SAYREPLY') {
            $level = $details['level'] ?? 0;
            $message = $details['message'] ?? '';
            $image = $details['image'] ?? '';
            if (isset($details['destination'])) {
                $destination = $details['destination'];
            } elseif (isset($details['source'])) {
                $destination = $details['source'];
            }
            if ($event != 'SAY' && (!isset($destination) || strpos($destination, 'telegram_mtproto') !== 0)) return;
            $users = SQLSelect("SELECT * FROM tgm_user WHERE HISTORY=1;");
            foreach ($users as $u) {
                if ((isset($destination) && $destination == 'telegram_mtproto' . $u['ID']) || (!isset($destination) && $level >= $u['HISTORY_LEVEL'])) {
                    $silent = ($level >= $u['HISTORY_SILENT']) ? false : true;
                    if ($u['SILENT']) $silent = true;
                    $this->info(" Send to " . $u['USER_ID'] . " - " . $message);
                    // напрямую в очередь — без HTTP-запроса к себе
                    if ($image != '' && file_exists($image)) {
                        $this->sendMediaRaw($this->peerOf($u), $this->mediaPhoto($image), $message, $this->buildKeyboardFor($u, NULL), '', $silent);
                    } else {
                        $this->sendMessage($this->peerOf($u), $message, $this->buildKeyboardFor($u, NULL), 'HTML', '', $silent);
                    }
                }
            }
        }
    }

    function findData($data)
    {
        $res = array();
        $cmds = SQLSelect("SELECT `ID`,`TITLE`, `DESCRIPTION` FROM `tgm_cmd` where `TITLE` like '%" . DBSafe($data) . "%' OR `DESCRIPTION` like '%" . DBSafe($data) . "%' OR `CODE` like '%" . DBSafe($data) . "%' order by TITLE");
        foreach ($cmds as $cmd) {
            $res[] = '<span class="label label-primary">Command</span>&nbsp;<a href="/panel/telegram_mtproto.html?md=telegram_mtproto&inst=adm&view_mode=cmd_edit&id=' . $cmd['ID'] . '">' . $cmd['TITLE'] . '</a>';
        }
        $events = SQLSelect("SELECT `ID`,`TITLE`, `DESCRIPTION` FROM `tgm_event` where `TITLE` like '%" . DBSafe($data) . "%' OR `DESCRIPTION` like '%" . DBSafe($data) . "%' OR `CODE` like '%" . DBSafe($data) . "%' order by TITLE");
        foreach ($events as $event) {
            $res[] = '<span class="label label-info">Event</span>&nbsp;<a href="/panel/telegram_mtproto.html?md=telegram_mtproto&inst=adm&view_mode=event_edit&id=' . $event['ID'] . '">' . $event['TITLE'] . '</a>';
        }
        return $res;
    }

    // ------------------------------------------------------------------
    // Установка
    // ------------------------------------------------------------------
    function install($data = '')
    {
        subscribeToEvent($this->name, 'SAY', '', 10);
        subscribeToEvent($this->name, 'SAYTO', '', 10);
        subscribeToEvent($this->name, 'SAYREPLY', '', 10);
        parent::install();
    }

    function uninstall()
    {
        SQLExec('DROP TABLE IF EXISTS tgm_user_cmd');
        SQLExec('DROP TABLE IF EXISTS tgm_user');
        SQLExec('DROP TABLE IF EXISTS tgm_cmd');
        SQLExec('DROP TABLE IF EXISTS tgm_event');
        SQLExec('DROP TABLE IF EXISTS tgm_history');
        SQLExec('DROP TABLE IF EXISTS tgm_queue');
        SQLExec('DROP TABLE IF EXISTS tgm_auth');
        unsubscribeFromEvent($this->name, 'SAY');
        unsubscribeFromEvent($this->name, 'SAYTO');
        unsubscribeFromEvent($this->name, 'SAYREPLY');
        parent::uninstall();
    }

    function dbInstall($data)
    {
        $data = <<<EOD
 tgm_user: ID int(10) unsigned NOT NULL auto_increment
 tgm_user: NAME varchar(255) NOT NULL DEFAULT ''
 tgm_user: USER_ID varchar(64) NOT NULL DEFAULT '0'
 tgm_user: MEMBER_ID int(10) NOT NULL DEFAULT '1'
 tgm_user: CREATED datetime
 tgm_user: ADMIN int(3) unsigned NOT NULL DEFAULT '0'
 tgm_user: SILENT int(3) unsigned NOT NULL DEFAULT '0'
 tgm_user: HISTORY int(3) unsigned NOT NULL DEFAULT '0'
 tgm_user: HISTORY_LEVEL int(3) unsigned NOT NULL DEFAULT '0'
 tgm_user: HISTORY_SILENT int(3) unsigned NOT NULL DEFAULT '0'
 tgm_user: CMD int(3) unsigned NOT NULL DEFAULT '0'
 tgm_user: PATTERNS int(3) unsigned NOT NULL DEFAULT '0'
 tgm_user: DOWNLOAD int(3) unsigned NOT NULL DEFAULT '0'
 tgm_user: PLAY int(3) unsigned NOT NULL DEFAULT '0'

 tgm_cmd: ID int(10) unsigned NOT NULL auto_increment
 tgm_cmd: TITLE varchar(255) NOT NULL DEFAULT ''
 tgm_cmd: DESCRIPTION text
 tgm_cmd: CODE text
 tgm_cmd: ACCESS int(10) NOT NULL DEFAULT '0'
 tgm_cmd: SHOW_MODE int(10) NOT NULL DEFAULT '1'
 tgm_cmd: LINKED_OBJECT varchar(255) NOT NULL DEFAULT ''
 tgm_cmd: LINKED_PROPERTY varchar(255) NOT NULL DEFAULT ''
 tgm_cmd: CONDITION int(10) NOT NULL DEFAULT '1'
 tgm_cmd: CONDITION_VALUE varchar(255) NOT NULL DEFAULT ''
 tgm_cmd: PRIORITY int(10) NOT NULL DEFAULT '1'

 tgm_user_cmd: ID int(10) unsigned NOT NULL auto_increment
 tgm_user_cmd: USER_ID int(10) NOT NULL
 tgm_user_cmd: CMD_ID int(10) NOT NULL

 tgm_event: ID int(10) unsigned NOT NULL auto_increment
 tgm_event: TITLE varchar(255) NOT NULL DEFAULT ''
 tgm_event: DESCRIPTION text
 tgm_event: TYPE_EVENT int(3) unsigned NOT NULL DEFAULT '1'
 tgm_event: ENABLE int(3) unsigned NOT NULL DEFAULT '0'
 tgm_event: CODE text

 tgm_history: ID int(10) unsigned NOT NULL auto_increment
 tgm_history: USER_ID varchar(64) NOT NULL DEFAULT '0'
 tgm_history: CREATED datetime
 tgm_history: DIRECTION int(3) unsigned NOT NULL DEFAULT '1'
 tgm_history: TYPE int(3) unsigned NOT NULL DEFAULT '1'
 tgm_history: MESSAGE text
 tgm_history: RAW mediumtext

 tgm_queue: ID int(10) unsigned NOT NULL auto_increment
 tgm_queue: CREATED datetime
 tgm_queue: SENT datetime
 tgm_queue: METHOD varchar(64) NOT NULL DEFAULT ''
 tgm_queue: PARAMS mediumtext
 tgm_queue: STATUS int(3) unsigned NOT NULL DEFAULT '0'
 tgm_queue: TRIES int(3) unsigned NOT NULL DEFAULT '0'
 tgm_queue: RESULT text

 tgm_auth: ID int(10) unsigned NOT NULL auto_increment
 tgm_auth: STATE varchar(32) NOT NULL DEFAULT 'none'
 tgm_auth: ACTION varchar(32) NOT NULL DEFAULT ''
 tgm_auth: VALUE varchar(255) NOT NULL DEFAULT ''
 tgm_auth: MESSAGE text
 tgm_auth: ME_ID varchar(64) NOT NULL DEFAULT ''
 tgm_auth: ME_NAME varchar(255) NOT NULL DEFAULT ''
 tgm_auth: ME_USERNAME varchar(255) NOT NULL DEFAULT ''
 tgm_auth: ME_PHONE varchar(32) NOT NULL DEFAULT ''
 tgm_auth: ME_IS_BOT int(3) unsigned NOT NULL DEFAULT '0'
 tgm_auth: UPDATED datetime

EOD;
        parent::dbInstall($data);
        $cmds = SQLSelectOne("SELECT * FROM tgm_cmd;");
        if (!isset($cmds['ID'])) {
            $rec = array('TITLE' => 'Ping', 'DESCRIPTION' => 'Example command Ping-Pong', 'CODE' => 'return "Pong!";', 'ACCESS' => 2);
            SQLInsert('tgm_cmd', $rec);
        }
        $this->getAuth();
    }
}
