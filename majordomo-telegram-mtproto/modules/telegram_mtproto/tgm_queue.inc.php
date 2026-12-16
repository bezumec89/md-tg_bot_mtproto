<?php
/*
 * Очередь исходящих запросов MTProto (tgm_queue).
 * STATUS: 0 - новый, 1 - выполнен, 2 - ошибка, 3 - выполняется
 */
$where = '';
$filter_status = gr('filter_status');
if ($filter_status !== '' && $filter_status !== null) {
    $where = "WHERE STATUS='" . (int)$filter_status . "'";
    $out['FILTER_STATUS'] = (int)$filter_status;
}
$res = SQLSelect("SELECT ID, CREATED, SENT, METHOD, PARAMS, STATUS, TRIES, RESULT FROM tgm_queue $where ORDER BY ID DESC LIMIT 1000");
$st = SQLSelect("SELECT STATUS, COUNT(*) AS CNT FROM tgm_queue GROUP BY STATUS");
$counts = array(0 => 0, 1 => 0, 2 => 0, 3 => 0);
foreach ($st as $row) {
    $counts[(int)$row['STATUS']] = (int)$row['CNT'];
}
$out['COUNT_NEW'] = $counts[0];
$out['COUNT_SENT'] = $counts[1];
$out['COUNT_ERROR'] = $counts[2];
$out['COUNT_PROCESS'] = $counts[3];

if (isset($res[0])) {
    paging($res, 50, $out);
    colorizeArray($res);
    $total = count($res);
    for ($i = 0; $i < $total; $i++) {
        $params = $res[$i]['PARAMS'];
        $decoded = json_decode($params, true);
        if (is_array($decoded)) {
            $params = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        }
        if (mb_strlen($params) > 3000) {
            $params = mb_substr($params, 0, 3000) . "\n...";
        }
        $res[$i]['PARAMS'] = htmlspecialchars($params);
        $res[$i]['RESULT'] = htmlspecialchars((string)$res[$i]['RESULT']);
        $res[$i]['STATUS_' . (int)$res[$i]['STATUS']] = 1;
    }
    $out['RESULT'] = $res;
}
