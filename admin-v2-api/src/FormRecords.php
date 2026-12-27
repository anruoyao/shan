<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Shan\AdminV2\ConsoleOperation as Op;

/** The deployment must explicitly approve the form, its physical table AND each non-personal column. */
final class FormRecords
{
    public static function allowed(Rbac $rbac,array $actor): bool
    {
        return isset($actor['_legacy']) && $rbac->allows((int)$actor['id'],'schema.read') && $rbac->allows((int)$actor['id'],'forms.read')
            && (string)getenv('ADMIN_V2_FORM_COLUMNS')!=='';
    }

    public static function page(PDO $db,Rbac $rbac,array $actor,int $id,array $input): array
    {
        if (!self::allowed($rbac,$actor)) throw new HttpException(403,'未启用受限记录查看。');
        $form=Op::query($db,'SELECT fcode,form_name,table_name FROM ay_form WHERE id=?',[$id])->fetch();
        $approved=json_decode((string)getenv('ADMIN_V2_FORM_COLUMNS'),true,5);
        $table=$form['table_name'] ?? '';
        $keys=$approved[$form['fcode'] ?? ''][$table] ?? null;
        if (!is_array($keys) || !array_is_list($keys) || !$keys || count($keys)>8 || !preg_match('/^ay_diy_[a-z][a-z0-9_]{0,22}$/D',$table)) {
            throw new HttpException(403,'该表单的记录尚未核准。');
        }
        $header=[];
        $labels=Op::query($db,'SELECT name,description FROM ay_form_field WHERE fcode=?',[$form['fcode']])->fetchAll(PDO::FETCH_KEY_PAIR);
        $fields=[];
        foreach ($keys as $key) {
            if (!is_string($key) || !isset($labels[$key]) || isset($header[$key]) || !preg_match('/^[a-z][a-z0-9_]{0,29}$/D',$key)
                || preg_match('/pass|token|secret|phone|mobile|contact|name|email|address|identity|account|card|cookie|(?:^|_)(id|ip|uid|qq|tel)(?:$|_)/i',$key)
                || preg_match('/姓名|手机|联系|邮箱|证件|密码|住址|电话|微信|账号/u',$labels[$key])) throw new HttpException(403,'核准字段与当前定义不符。');
            $header[$key]=$labels[$key];
            $fields[]="LEFT(`$key`,300) AS `$key`";
        }
        $page=MemberDesk::pageNumber($input);
        $rows=$db->query('SELECT id,create_time,'.implode(',',$fields)." FROM `$table` ORDER BY id DESC LIMIT 21 OFFSET ".(($page-1)*20))->fetchAll();
        $more=count($rows)>20;
        if ($more) array_pop($rows);
        foreach ($rows as &$row) {
            foreach ($keys as $key) {
                $text=htmlspecialchars_decode((string)$row[$key],ENT_QUOTES);
                $row[$key]=preg_match('/[@<>]|[0-9]{7}|https?:|微信|手机|密码|住址|姓名|token|secret/iu',$text)?'（已隐藏）':$text;
            }
        }
        unset($row);
        return ['title'=>$form['form_name'],'labels'=>$header,'records'=>$rows,'more'=>$more,'current'=>$page];
    }
}
