<?php
/**
 * Цикл модуля Telegram MTProto.
 *
 * - Если сессия авторизована: запускает TgmEventHandler (приём обновлений + очередь отправки).
 * - Если нет: работает в режиме входа и выполняет шаги из админки
 *   (вход бота по токену, вход по номеру телефона, код, пароль 2FA, регистрация, выход).
 *
 * Требования: PHP 8.2.4+ (CLI), composer-зависимости в modules/telegram_mtproto/vendor.
 */
chdir(dirname(__FILE__) . '/../');
include_once("./config.php");
include_once("./lib/loader.php");
include_once("./lib/threads.php");
set_time_limit(0);

$db = new mysql(DB_HOST, '', DB_USER, DB_PASSWORD, DB_NAME);

include_once("./load_settings.php");
include_once(DIR_MODULES . "control_modules/control_modules.class.php");
$ctl = new control_modules();
include_once(DIR_MODULES . 'telegram_mtproto/telegram_mtproto.class.php');

$cycleName = str_replace('.php', '', basename(__FILE__));
echo date("H:i:s") . " Running " . basename(__FILE__) . PHP_EOL;
setGlobal($cycleName . 'Run', time(), 1);

$tgm = new telegram_mtproto();
$tgm->getConfig();

function tgm_exit($msg, $pause = 5)
{
    global $db, $tgm, $cycleName;
    if ($msg != '') {
        echo date("H:i:s") . " " . $msg . PHP_EOL;
        $tgm->warning($msg);
    }
    setGlobal($cycleName . 'Run', time(), 1);
    // пауза, чтобы не было частых перезапусков
    for ($i = 0; $i < $pause; $i++) {
        sleep(1);
    }
    $db->Disconnect();
    exit;
}

if (version_compare(PHP_VERSION, '8.2.4', '<')) {
    $tgm->setAuth(array('STATE' => 'error', 'MESSAGE' => 'Нужен PHP 8.2.4+ (сейчас ' . PHP_VERSION . ')'));
    tgm_exit("PHP 8.2.4+ required, current " . PHP_VERSION, 60);
}
$autoload = DIR_MODULES . 'telegram_mtproto/vendor/autoload.php';
if (!file_exists($autoload)) {
    $tgm->setAuth(array('STATE' => 'error', 'MESSAGE' => 'Не установлена библиотека MadelineProto: выполните composer install в modules/telegram_mtproto'));
    tgm_exit("vendor/autoload.php not found. Run: cd modules/telegram_mtproto && composer install", 60);
}
require_once $autoload;
require_once DIR_MODULES . 'telegram_mtproto/TgmEventHandler.php';

use danog\MadelineProto\API;
use danog\MadelineProto\Logger;
use danog\MadelineProto\Settings;
use danog\MadelineProto\Settings\AppInfo;
use danog\MadelineProto\Stream\MTProtoTransport\ObfuscatedStream;
use danog\MadelineProto\Stream\Proxy\HttpProxy;
use danog\MadelineProto\Stream\Proxy\SocksProxy;

$config = $tgm->config;
if ((int)$config['TGM_API_ID'] <= 0 || $config['TGM_API_HASH'] == '') {
    $tgm->setAuth(array('STATE' => 'error', 'MESSAGE' => 'Укажите api_id и api_hash (https://my.telegram.org/apps)'));
    tgm_exit("api_id / api_hash not configured", 30);
}

$tgm->protectSessionDir();
$tgm->ensureDir($tgm->getCachePath());
$session = $tgm->getSessionPath();

// ---------- Настройки MadelineProto
$settings = new Settings;
$settings->setAppInfo(
    (new AppInfo)
        ->setApiId((int)$config['TGM_API_ID'])
        ->setApiHash($config['TGM_API_HASH'])
        ->setDeviceModel('MajorDoMo')
        ->setAppVersion('telegram_mtproto 1.0')
        ->setShowPrompt(false)
);
$logLevels = array(
    'error' => Logger::LEVEL_ERROR,
    'warning' => Logger::LEVEL_WARNING,
    'notice' => Logger::LEVEL_NOTICE,
    'verbose' => Logger::LEVEL_VERBOSE,
);
$settings->getLogger()
    ->setType(Logger::FILE_LOGGER)
    ->setExtra($tgm->getSessionDir() . DIRECTORY_SEPARATOR . 'MadelineProto.log')
    ->setLevel($logLevels[$config['TGM_MP_LOG_LEVEL']] ?? Logger::LEVEL_WARNING)
    ->setMaxSize(10 * 1024 * 1024);

if ($config['TGM_IPRESOLV'] == 'ipv6') {
    $settings->getConnection()->setIpv6(true);
} elseif ($config['TGM_IPRESOLV'] == 'ipv4') {
    $settings->getConnection()->setIpv6(false);
}

if ($config['TGM_USEPROXY'] && $config['TGM_PROXY_URL'] != '') {
    $hp = explode(':', $config['TGM_PROXY_URL']);
    $ptype = (int)$config['TGM_PROXY_TYPE'];
    $extra = array('address' => $hp[0], 'port' => (int)($hp[1] ?? ($ptype == 3 ? 443 : 1080)));
    if ($ptype == 3) {
        // MTProxy: секрет hex/base64, поддерживаются обычные, dd (padded) и ee (fake TLS)
        if ($config['TGM_PROXY_SECRET'] != '') {
            $extra['secret'] = $config['TGM_PROXY_SECRET'];
        }
        $proxyClass = ObfuscatedStream::class;
    } else {
        if ($config['TGM_PROXY_LOGIN'] != '') {
            $extra['username'] = $config['TGM_PROXY_LOGIN'];
            $extra['password'] = $config['TGM_PROXY_PASSWORD'];
        }
        $proxyClass = ($ptype == 1) ? HttpProxy::class : SocksProxy::class;
    }
    $settings->getConnection()->addProxy($proxyClass, $extra);
    echo date("H:i:s") . " Proxy: " . ($ptype == 3 ? 'MTProxy' : ($ptype == 1 ? 'HTTP' : 'SOCKS5')) . " " . $extra['address'] . ":" . $extra['port'] . PHP_EOL;
}

// ---------- Отложенные действия, которые выполняются до открытия сессии
$auth = $tgm->getAuth();
// после перезапуска цикла пробуем войти заново, а не висим в старой ошибке
if ($auth['STATE'] == 'error' && $auth['ACTION'] == '') {
    $tgm->setAuth(array('STATE' => 'none', 'MESSAGE' => ''));
    $auth = $tgm->getAuth();
}
if ($auth['ACTION'] == 'reset') {
    $tgm->deleteSession();
    $tgm->setAuth(array('ACTION' => '', 'VALUE' => '', 'STATE' => 'none', 'MESSAGE' => 'Сессия удалена',
        'ME_ID' => '', 'ME_NAME' => '', 'ME_USERNAME' => '', 'ME_PHONE' => '', 'ME_IS_BOT' => 0));
    $auth = $tgm->getAuth();
}

// ---------- Авторизованы: запускаем обработчик обновлений
if ($auth['STATE'] == 'logged_in' && $auth['ACTION'] == '') {
    echo date("H:i:s") . " Start MTProto event handler" . PHP_EOL;
    TgmEventHandler::$module = $tgm;
    try {
        TgmEventHandler::startAndLoop($session, $settings);
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
        $tgm->saveData(array('message' => 'Cycle error: ' . $msg), 5);
        if (preg_match('/AUTH_KEY_UNREGISTERED|SESSION_REVOKED|USER_DEACTIVATED|AUTH_KEY_DUPLICATED|Not logged in/i', $msg)) {
            $tgm->setAuth(array('STATE' => 'none', 'MESSAGE' => 'Сессия недействительна: ' . $msg));
        }
        if (method_exists($tgm, 'sendnotification')) {
            $tgm->sendnotification('Telegram MTProto: ' . $msg, 'warning');
        }
        tgm_exit("Event handler error: " . $msg, 10);
    }
    tgm_exit("Event handler stopped", 2);
}

// ---------- Режим входа
echo date("H:i:s") . " Login mode" . PHP_EOL;
$API = new API($session, $settings);

$heartbeat = 0;
while (true) {
    if (time() - $heartbeat >= 30) {
        $heartbeat = time();
        setGlobal($cycleName . 'Run', time(), 1);
    }
    if (file_exists('./reboot') || gg($cycleName . 'Control') == 'stop') {
        setGlobal($cycleName . 'Control', '');
        tgm_exit("Stop requested", 0);
    }
    if (gg($cycleName . 'Control') == 'restart') {
        setGlobal($cycleName . 'Control', '');
    }

    $tgm->getConfig();
    $auth = $tgm->getAuth();
    $action = $auth['ACTION'];
    $value = $auth['VALUE'];

    try {
        $state = $API->getAuthorization();

        if ($action == 'reset') {
            // сессия открыта этим процессом — удалим её после выхода
            tgm_exit("Reset requested", 1);
        }

        if ($action == 'logout') {
            $tgm->setAuth(array('ACTION' => '', 'VALUE' => ''));
            if ($state == API::LOGGED_IN) {
                try {
                    $API->logout();
                } catch (\Throwable $e) {
                    $tgm->warning("logout: " . $e->getMessage());
                }
            }
            $tgm->setAuth(array('ACTION' => 'reset', 'STATE' => 'none', 'MESSAGE' => 'Выход выполнен'));
            tgm_exit("Logged out", 1);
        }

        if ($state == API::LOGGED_IN) {
            $self = $API->getSelf();
            $name = trim(($self['first_name'] ?? '') . ' ' . ($self['last_name'] ?? ''));
            $tgm->setAuth(array('STATE' => 'logged_in', 'ACTION' => '', 'VALUE' => '', 'MESSAGE' => 'Вход выполнен',
                'ME_ID' => $self['id'] ?? '', 'ME_NAME' => $name, 'ME_USERNAME' => $self['username'] ?? '',
                'ME_PHONE' => $self['phone'] ?? '', 'ME_IS_BOT' => !empty($self['bot']) ? 1 : 0));
            // перезапуск цикла в рабочем режиме
            tgm_exit("Logged in as " . $name, 1);
        }

        // Бот: вход по токену (по кнопке или автоматически)
        if ($config['TGM_MODE'] == 'bot' && ($action == 'login_bot' || ($action == '' && $state == API::NOT_LOGGED_IN && $config['TGM_BOT_TOKEN'] != '' && $auth['STATE'] != 'error'))) {
            $tgm->setAuth(array('ACTION' => '', 'VALUE' => '', 'STATE' => 'logging_in', 'MESSAGE' => 'Вход бота...'));
            $API->botLogin($config['TGM_BOT_TOKEN']);
            continue;
        }

        if ($action == 'login_phone') {
            $tgm->setAuth(array('ACTION' => '', 'VALUE' => ''));
            $sent = $API->phoneLogin($value);
            $how = $sent['type']['_'] ?? '';
            $tgm->setAuth(array('STATE' => 'waiting_code', 'MESSAGE' => 'Код отправлен (' . $how . '). Введите код из Telegram/SMS.'));
        } elseif ($action == 'code') {
            $tgm->setAuth(array('ACTION' => '', 'VALUE' => ''));
            $r = $API->completePhoneLogin($value);
            if (($r['_'] ?? '') == 'account.password') {
                $hint = $r['hint'] ?? '';
                $tgm->setAuth(array('STATE' => 'waiting_password', 'MESSAGE' => 'Включена двухэтапная проверка. Введите облачный пароль' . ($hint != '' ? ' (подсказка: ' . $hint . ')' : '')));
            } elseif (($r['_'] ?? '') == 'account.needSignup') {
                $tgm->setAuth(array('STATE' => 'waiting_signup', 'MESSAGE' => 'Номер не зарегистрирован. Укажите имя и фамилию для регистрации.'));
            }
        } elseif ($action == 'password') {
            $tgm->setAuth(array('ACTION' => '', 'VALUE' => ''));
            $API->complete2faLogin($value);
        } elseif ($action == 'signup') {
            $tgm->setAuth(array('ACTION' => '', 'VALUE' => ''));
            $names = explode("\n", $value);
            $API->completeSignup($names[0] ?? '', $names[1] ?? '');
        } elseif ($action == 'login_bot') {
            $tgm->setAuth(array('ACTION' => '', 'VALUE' => '', 'STATE' => 'error', 'MESSAGE' => 'Выбран режим «аккаунт». Для бота смените режим в настройках.'));
        } elseif ($state == API::NOT_LOGGED_IN && $auth['STATE'] != 'error') {
            $tgm->setAuth(array('STATE' => 'none', 'MESSAGE' => $config['TGM_MODE'] == 'bot' ? 'Укажите токен бота в настройках' : 'Введите номер телефона для входа'));
        }
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
        $tgm->warning("Login error: " . $msg);
        $fields = array('ACTION' => '', 'VALUE' => '', 'MESSAGE' => 'Ошибка: ' . $msg);
        if (preg_match('/PHONE_CODE_INVALID|PASSWORD_HASH_INVALID|FIRSTNAME_INVALID/i', $msg)) {
            // оставляем текущий шаг, можно ввести ещё раз
        } elseif (preg_match('/PHONE_CODE_EXPIRED|PHONE_NUMBER_INVALID|PHONE_NUMBER_BANNED|ACCESS_TOKEN_INVALID|API_ID_INVALID|BOT_TOKEN_INVALID/i', $msg)) {
            $fields['STATE'] = 'error';
        }
        $tgm->setAuth($fields);
        if (preg_match('/API_ID_INVALID|ACCESS_TOKEN_INVALID/i', $msg)) {
            tgm_exit("Fatal login error: " . $msg, 30);
        }
    }

    \Amp\delay(1);
}
