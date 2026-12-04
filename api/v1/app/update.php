<?php
/**
 * App API：App 版本检查。
 * 返回后台「app管理 - app版本」中启用的最新版本。
 */
defined('IS_INDEX') || exit('Forbidden');

function app_api_app_version_absolute_url($url)
{
    global $pcbaseall;
    $url = decode_string(trim((string) $url));
    if ($url === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $url)) {
        return $url;
    }
    return rtrim($pcbaseall, '/') . '/' . ltrim($url, '/');
}

function app_api_app_version()
{
    global $dsql;

    $clientCode = app_api_int('version_code', 0);
    $row = $dsql->one("select id,version_name,version_code,download_url,changelog,force_update,create_time
        from ay_app_version where status=1 order by version_code desc,id desc limit 1", 1);

    $data = array(
        'latest' => null,
        'has_update' => false,
        'force_update' => false
    );

    if ($row) {
        $latestCode = intval($row['version_code']);
        $latest = array(
            'id' => intval($row['id']),
            'version_name' => decode_string(trim($row['version_name'])),
            'version_code' => $latestCode,
            'download_url' => app_api_app_version_absolute_url($row['download_url']),
            'changelog' => decode_string(trim($row['changelog'])),
            'force_update' => intval($row['force_update']) === 1,
            'publish_time' => $row['create_time']
        );
        $hasUpdate = $clientCode > 0 && $latestCode > $clientCode;
        $data['latest'] = $latest;
        $data['has_update'] = $hasUpdate;
        $data['force_update'] = $hasUpdate && $latest['force_update'];
    }

    app_api_ok($data);
}
