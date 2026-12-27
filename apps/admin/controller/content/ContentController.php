<?php
/**
 * @copyright (C)2016-2099 Hnaoyun Inc.
 * @author XingMeng
 * @email hnxsh@foxmail.com
 * @date  2017年12月15日
 *  文章控制器
 */
namespace app\admin\controller\content;

use core\basic\Controller;
use app\admin\model\content\ContentModel;
use app\admin\model\content\ContentSortModel;

require_once ROOT_PATH . '/include/site-notice.fun.php';
require_once ROOT_PATH . '/include/app-channel.fun.php';
require_once ROOT_PATH . '/include/member/include/admin-audit.fun.php';
require_once ROOT_PATH . '/include/member/include/admin-commit-audit.fun.php';

class ContentController extends Controller
{

    private $model;

    private $blank;

    public function __construct()
    {
        $this->model = new ContentModel();
    }

    private function appChannelReady()
    {
        global $dsql;
        return sh_app_channel_column_exists($dsql, 'master') === true;
    }

    private function appChannelFromPost()
    {
        $raw = isset($_POST['app_channel']) ? $_POST['app_channel'] : null;
        if (!is_string($raw) && !is_int($raw)) {
            sh_site_notice_alert_back('请选择有效的 App 频道。');
        }
        $channel = sh_app_channel_value($raw, -1);
        if (!in_array($channel, array(0, 1, 2), true)) {
            sh_site_notice_alert_back('请选择有效的 App 频道。');
        }
        return $channel;
    }

    private function isAppNovel($id)
    {
        global $dsql;
        $result = $dsql->query(
            'select id from ay_content where id=' . (int) $id . ' and mcode=18 limit 1',
            'master',
            null,
            true
        );
        if (!is_object($result) || !method_exists($result, 'fetch_assoc')) return false;
        $row = $result->fetch_assoc();
        if (method_exists($result, 'free')) $result->free();
        return is_array($row) && !empty($row['id']);
    }

    // 从主库按当前后台站点范围读取精简审计快照，不读取正文或扩展字段。
    private function auditContentSnapshot($id, $includeAppChannel = false)
    {
        global $dsql;
        if (!is_object($dsql) || !method_exists($dsql, 'query')) return null;
        $acode = addslashes((string) session('acode'));
        $appChannelColumn = $includeAppChannel === true ? ',app_channel' : '';
        $sql = 'select id,mcode,uid,title,subtitle,author,filename,ico,tags,scode,subscode,status,istop,isrecommend,isheadline,date,sorting' . $appChannelColumn . ',SHA2(COALESCE(content,\'\'),256) as content_sha256 from ay_content where id=' . (int) $id . " and acode='" . $acode . "' limit 1";
        try {
            $result = $dsql->query($sql, 'master', null, true);
            if (!is_object($result) || !method_exists($result, 'fetch_assoc')) return null;
            $row = $result->fetch_assoc();
            if (method_exists($result, 'free')) $result->free();
        } catch (\Throwable $exception) {
            return null;
        }
        if (!is_array($row)) return null;
        return $this->auditContentRowSnapshot($row);
    }

    private function auditContentRowSnapshot($row)
    {
        $snapshot = array(
            'id' => (string) $row['id'],
            'mcode' => (string) $row['mcode'],
            'uid' => (string) $row['uid'],
            'title' => (string) $row['title'],
            'subtitle' => (string) $row['subtitle'],
            'author' => (string) $row['author'],
            'filename' => (string) $row['filename'],
            'ico' => (string) $row['ico'],
            'tags' => (string) $row['tags'],
            'scode' => (string) $row['scode'],
            'subscode' => (string) $row['subscode'],
            'status' => (string) $row['status'],
            'istop' => (string) $row['istop'],
            'isrecommend' => (string) $row['isrecommend'],
            'isheadline' => (string) $row['isheadline'],
            'date' => (string) $row['date'],
            'sorting' => (string) $row['sorting'],
            'content_sha256' => (string) $row['content_sha256']
        );
        if (array_key_exists('app_channel', $row)) {
            $snapshot['app_channel'] = (string) $row['app_channel'];
        }
        return $snapshot;
    }

    private function auditContentSnapshots($ids)
    {
        global $dsql;
        if (!is_object($dsql) || !method_exists($dsql, 'query')) return null;
        if (!is_array($ids)) {
            if (!is_string($ids) && !is_int($ids)) return null;
            $ids = preg_split('/\s*,\s*/', (string) $ids, -1, PREG_SPLIT_NO_EMPTY);
        }
        $validIds = array();
        foreach ($ids as $id) {
            if ((is_string($id) || is_int($id)) && ctype_digit((string) $id) && (int) $id > 0) {
                $validIds[(int) $id] = (int) $id;
            }
        }
        if (!$validIds) return array();
        $acode = addslashes((string) session('acode'));
        $sql = 'select id,mcode,uid,title,subtitle,author,filename,ico,tags,scode,subscode,status,istop,isrecommend,isheadline,date,sorting,SHA2(COALESCE(content,\'\'),256) as content_sha256 from ay_content where id in (' . implode(',', $validIds) . ") and acode='" . $acode . "'";
        try {
            $result = $dsql->query($sql, 'master', null, true);
            if (!is_object($result) || !method_exists($result, 'fetch_assoc')) return null;
            $rows = array();
            while ($row = $result->fetch_assoc()) {
                $snapshot = $this->auditContentRowSnapshot($row);
                $rows[(int) $row['id']] = $snapshot;
            }
            if (method_exists($result, 'free')) $result->free();
            return $rows;
        } catch (\Throwable $exception) {
            return null;
        }
    }

    private function contentAuditEvent($action, $before, $after, $description, $detail = array())
    {
        $row = is_array($after) ? $after : $before;
        if (!is_array($row) || empty($row['id'])) return null;
        $isBook = isset($row['mcode']) && (int) $row['mcode'] === 18;
        return array(
            'action' => $action,
            'object_type' => $isBook ? 'book' : 'content',
            'object_id' => (string) $row['id'],
            'object_label' => isset($row['title']) ? $row['title'] : '',
            'author_id' => isset($row['uid']) && (int) $row['uid'] > 0 ? (string) $row['uid'] : '',
            'book_id' => $isBook ? (string) $row['id'] : '',
            'before' => $before,
            'after' => $after,
            'description' => $description,
            'detail' => $detail
        );
    }

    private function appendContentAudit($action, $before, $after, $description, $detail = array())
    {
        $event = $this->contentAuditEvent($action, $before, $after, $description, $detail);
        if ($event !== null) \sh_admin_audit_append($event);
    }

    // 文章列表
    public function index()
    {
        if ((! ! $id = get('id', 'int')) && $result = $this->model->getContent($id)) {
            $this->assign('more', true);
            $this->assign('content', $result);
        } else {
            $this->assign('list', true);
            if (! $mcode = get('mcode', 'var')) {
                error('传递的模型编码参数有误，请核对后重试！');
            }
            
            if (isset($_GET['keyword'])) {
                if (! ! $scode = get('scode', 'var')) {
                    $result = $this->model->findContent($mcode, $scode, get('keyword', 'vars'), get('attribute'), get('status'));
                } else {
                    $result = $this->model->findContentAll($mcode, get('keyword', 'vars'));
                }
            } else {
                if (! ! $scode = get('scode', 'var')) {
                    $result = $this->model->findContent($mcode, $scode, get('keyword', 'vars'), get('attribute'), get('status'));
                } else {
                   $result = $this->model->getList($mcode);
                }
            }
            $this->assign('contents', $result);
            
            // 文章分类下拉列表
            $sort_model = model('admin.content.ContentSort');
            $sort_select = $sort_model->getListSelect($mcode);
            $this->assign('search_select', $this->makeSortSelect($sort_select, get('scode')));
            $this->assign('sort_select', $this->makeSortSelect($sort_select, get('scode')));
            $this->assign('subsort_select', $this->makeSortSelect($sort_select));
            
            // 模型名称
            $this->assign('model_name', model('admin.content.Model')->getName($mcode));

            // 获取默认字段信息
            $content_field = model('admin.content.Model')->getModel($mcode)->fields;
            $fields = explode(',', $content_field);
            foreach( $fields as $k=>$v) {
                $field = explode('|', $v);
                $this->assign('field_'.$field[0], $field[1]);
            }
            
            // 扩展字段
            $content_extfield = model('admin.content.ExtField')->getModelField($mcode);
            foreach( $content_extfield as $k=>$v) {
                $scodes = explode(',', $v->scode);
                if (!in_array(get('scode'), $scodes) && !in_array(0, $scodes)) {
                    unset($content_extfield[$k]);
                }
            }
            $this->assign('extfield', $content_extfield);
            $this->assign('baidu_zz_token', $this->config('baidu_zz_token'));
            $this->assign('baidu_ks_token', $this->config('baidu_ks_token'));
            
            // 前端地址连接符判断
            $url_break_char = $this->config('url_break_char') ?: '_';
            $this->assign('url_break_char', $url_break_char);
            
            // 获取会员分组
            $this->assign('groups', model('admin.member.MemberGroup')->getSelect());
        }

        if($mcode==18){
            $template='book.html';
        }else{
            $template='content.html';
        }

        // 模板文件
        $model = new ContentSortModel();
        $htmldir = $this->config('tpl_html_dir') ? '/' . $this->config('tpl_html_dir') : '';
        $this->assign('tpls', file_list(ROOT_PATH . current($this->config('tpl_dir')) . '/' . $model->getTheme() . $htmldir));
        $configs = model('admin.system.Config')->getList();
        $this->assign('configs', $configs);
        $this->assign('app_channel_ready', $this->appChannelReady());
        $this->display('content/'.$template);
    }

    // 文章增加
    public function add()
    {
        if ($_POST) {
            
            // 获取数据
            $scode = post('scode');
            $subscode = post('subscode');
            $title = post('title');
            $titlecolor = post('titlecolor');
            $subtitle = post('subtitle');
            $filename = post('filename');
            $author = post('author');
            $source = post('source') ?: '本站';
            $outlink = post('outlink');
            $date = post('date');
            $ico = post('ico');
            $pics = '';
            if (post('img_pics_src','array')) {
                $img_src = post('img_pics_src','array');
                $img_alt = post('img_pics_alt','array');
                $pics = array();
                foreach ($img_src as $key => $value) {
                    $pics[$key]['src']=$img_src[$key];
                    $pics[$key]['alt']=$img_alt[$key];                
                }
                $pics = serialize($pics);
            }
            $content = post('content');
            $tags = str_replace('，', ',', post('tags'));
            $enclosure = post('enclosure');
            // $seotitle = post('seotitle');
            $keywords = post('keywords');
            $description = post('description');
            $status = post('status', 'int');
            $visits = post('visits', 'int', '', '', 0);
            $istop = post('istop', 'int', '', '', 0);
            $isrecommend = post('isrecommend', 'int', '', '', 0);
            $isheadline = post('isheadline', 'int', '', '', 0);
            $gid = post('gid', 'int') ?: 0;
            $gtype = post('gtype', 'int') ?: 4;
            $gnote = post('gnote');
            $appChannelReady = $this->appChannelReady() && array_key_exists('app_channel', $_POST);
            $appChannel = $appChannelReady ? $this->appChannelFromPost() : 0;
            // $tpl = post('tpl');
            $mcode=gpvar('mcode');
            if ($appChannelReady && (int) $mcode !== 18) {
                sh_site_notice_alert_back('App 频道只能设置在小说作品上。');
            }
            
            if (! $scode) {
                sh_site_notice_alert_back('内容分类不能为空！');
            }
            
            if (! $title) {
                sh_site_notice_alert_back('文章标题不能为空！');
            }
            
            if ($filename && ! preg_match('/^[a-zA-Z0-9\-]+$/', $filename)) {
                sh_site_notice_alert_back('内容URL名称只允许字母、数字、横线组成!');
            }
            
            // 自动提起前一百个字符为描述
            if (! $description && isset($_POST['content'])) {
                $description = escape_string(clear_html_blank(substr_both(strip_tags($_POST['content']), 0, 150)));
            }
            
            // 缩放缩略图
            if ($ico) {
                resize_img(ROOT_PATH . $ico, '', $this->config('ico.max_width'), $this->config('ico.max_height'));
            }
            
            // 检查自定义URL名称
            // if ($filename) {
            //     while ($this->model->checkFilename($scode, $filename)) {
            //         $filename = $filename . '-' . mt_rand(1, 20);
            //     }
            // }
            
            // 记住新增栏目
            session('addscode', $scode);
            
            // 构建数据
            $data = array(
                'acode' => session('acode'),
                'scode' => $scode,
                'subscode' => $subscode,
                'title' => $title,
                'titlecolor' => $titlecolor,
                'subtitle' => $subtitle,
                'filename' => $filename,
                'author' => $author,
                'source' => $source,
                'outlink' => $outlink,
                'date' => $date,
                'ico' => $ico,
                'pics' => $pics,
                'content' => $content,
                'tags' => $tags,
                'enclosure' => $enclosure,
                // 'seotitle' => $seotitle,
                'keywords' => $keywords,
                'description' => clear_html_blank($description),
                'sorting' => 255,
                'status' => $status,
                'istop' => $istop,
                'isrecommend' => $isrecommend,
                'isheadline' => $isheadline,
                'gid' => $gid,
                'gtype' => $gtype,
                'gnote' => $gnote,
                // 'tpl' => $tpl,
                // 'isfront' => 0,
                'visits' => $visits,
                'likes' => 0,
                'oppose' => 0,
                'create_user' => session('username'),
                'update_user' => session('username'),
                'mcode' => $mcode
            );
            if ($appChannelReady) {
                $data['app_channel'] = $appChannel;
            }
            
            // 执行添加
            if (! ! $id = $this->model->addContent($data)) {
                // 扩展内容添加
                foreach ($_POST as $key => $value) {
                    if (preg_match('/^ext_[\w\-]+$/', $key)) {
                        if (! isset($data2['contentid'])) {
                            $data2['contentid'] = $id;
                            if ($this->model->checkContentid($data2['contentid'])) {
                                $afterAudit = $this->auditContentSnapshot($id);
                                if ($afterAudit !== null) {
                                    $this->appendContentAudit('content.created', null, $afterAudit, '后台新增了内容。');
                                }
                                $this->log('新增文章成功！');
                                if (! ! $backurl = get('backurl')) {
                                    sh_site_notice_success('新增成功！', base64_decode($backurl));
                                } else {
                                    sh_site_notice_success('新增成功！', url('/admin/Content/index/mcode/' . get('mcode')));
                                }
                            }
                        }
                        $temp = post($key);
                        if (is_array($temp)) {
                            $data2[$key] = implode(',', $temp);
                        } else {
                            $data2[$key] = str_replace("\r\n", '<br>', $temp);
                        }
                    }
                    if (preg_match('/^ext_pics_[\w\-]+$/', $key)) {
                        $img_src = post('img_pics_' . $key . '_src');
                        $img_alt = post('img_pics_' . $key . '_alt');
                        $img_desc = post('img_pics_' . $key . '_desc');
                        $data2[$key] = array();
                        foreach ($img_src as $key2 => $value2) {
                            $data2[$key][$key2]['src']=$img_src[$key2];
                            $data2[$key][$key2]['alt']=$img_alt[$key2];
                            $data2[$key][$key2]['desc']=$img_desc[$key2];
                        }
                        $data2[$key] = $img_src? serialize($data2[$key]) : '';
                    }
                }
                if (isset($data2)) {
                    if (! $this->model->addContentExt($data2)) {
                        $this->model->delContent($id);
                        $this->log('新增文章失败！');
                        sh_site_notice_error('新增失败！', - 1);
                    }
                }

                $afterAudit = $this->auditContentSnapshot($id);
                if ($afterAudit !== null) {
                    $this->appendContentAudit('content.created', null, $afterAudit, '后台新增了内容。');
                }
                
                $this->log('新增文章成功！');
                if (! ! $backurl = get('backurl')) {
                    sh_site_notice_success('新增成功！', base64_decode($backurl));
                } else {
                    $url='/admin/Content/index/mcode/' . get('mcode');
                    $x=$_SERVER['HTTP_REFERER'];
                    if(strstr($x,'f=inner')){
                        $url.='&f=inner';
                    }
                    sh_site_notice_success('新增成功！', url($url));
                }
            } else {
                $this->log('新增文章失败！');
                sh_site_notice_error('新增失败！', - 1);
            }
        }
    }

    // 文章批量增加
    public function addbatch()
    {
        if ($_POST) {
            
            // 获取数据
            $scode = post('scode');
            $titlecolor = post('titlecolor');
            $subscode = post('subscode');
            $subtitle = post('subtitle');
            $author = post('author');
            $source = post('source') ?: '本站';
            $date = post('date');            
            $tags = post('tags'); 
            $visits = post('visits', 'int', '', '', 0);
            $istop = post('istop', 'int', '', '', 0);
            $isrecommend = post('isrecommend', 'int', '', '', 0);
            $isheadline = post('isheadline', 'int', '', '', 0);           
            $img_src = post('img_pics_batch_src');
            $img_alt = post('img_pics_batch_alt');
            $pics_batch = array();
            foreach ($img_src as $key => $value) {
                $pics_batch[$key]['src']=$img_src[$key];
                $pics_batch[$key]['alt']=$img_alt[$key];                
            }
            $pics_batch = serialize($pics_batch);
            $status = post('status', 'int');
            if (! $scode) {
                alert_back('内容分类不能为空！');
            }

            $gid = post('gid', 'int') ?: 0;
            $gtype = post('gtype', 'int') ?: 4;
            $gnote = post('gnote');

            // 记住新增栏目
            session('addscode', $scode);

            
            // 构建数据
            if ($pics_batch) {
                $pics_batch=unserialize($pics_batch);
                foreach ($pics_batch as $key => $value) {
                    $data[] = array(
                        'acode' => session('acode'),
                        'scode' => $scode,
                        'subscode' => $subscode,
                        'subtitle' => $subtitle,
                        'title' => $value['alt'],
                        'titlecolor' => $titlecolor,
                        'filename' => '',
                        'outlink' => '',
                        'pics' => '',
                        'tags' => $tags,
                        'enclosure' => '',
                        'content' => '',
                        'ico' => $value['src'],
                        'author' => $author,
                        'source' => $source,
                        'date' => $date,
                        'sorting' => 255,
                        'status' => $status,
                        'istop' => $istop,
                        'isrecommend' => $isrecommend,
                        'isheadline' => $isheadline,
                        // 'seotitle' => '',
                        'keywords' => '',
                        'description' => '',
                        'gid' => $gid,
                        'gtype' => $gtype,
                        'gnote' => $gnote,
                        'visits' => $visits,
                        'tpl' => '',
                        // 'isfront' => 0,
                        'likes' => 0,
                        'oppose' => 0,
                        'create_user' => session('username'),
                        'update_user' => session('username')
                    );
                }
            } else {
                alert_back('请上传图片！');
            }
            
            // 执行添加
            if (! ! $id = $this->model->addContent($data)) {
                if (count($data) === 1) {
                    $afterAudit = $this->auditContentSnapshot($id);
                    if ($afterAudit !== null) {
                        $this->appendContentAudit('content.created', null, $afterAudit, '后台通过批量入口新增了内容。');
                    }
                } else {
                    \sh_legacy_admin_content_audit($this->model, [['id' => $id]], count($data));
                }
                $this->log('批量新增成功！');
                if (! ! $backurl = get('backurl')) {
                    success('批量新增成功！', base64_decode($backurl));
                } else {
                    success('批量新增成功！', url('/admin/Content/index/mcode/' . get('mcode')));
                }
            } else {
                $this->log('批量新增失败！');
                error('批量新增失败！', - 1);
            }
        } else {
            $this->assign('add', true);
            
            if (! $mcode = get('mcode', 'var')) {
                error('传递的模型编码参数有误，请核对后重试！');
            }

            if($mcode==18){
                $template='book.html';
            }else{
                $template='content.html';
            }
            
            // 文章分类
            $sort_model = model('admin.content.ContentSort');
            $sort_select = $sort_model->getListSelect($mcode);
            $this->assign('sort_select', $this->makeSortSelect($sort_select, get('scode')));
            $this->assign('subsort_select', $this->makeSortSelect($sort_select));
            
            // 模型名称
            $this->assign('model_name', model('admin.content.Model')->getName($mcode));
            // 模型id
            $this->assign('model_id', $mcode);
            // 扩展字段
            $this->assign('extfield', model('admin.content.ExtField')->getModelField($mcode));
            $this->assign('app_channel_ready', $this->appChannelReady());
            $this->display('content/'.$template);
        }
    }

    // 生成分类选择
    private function makeSortSelect($tree, $selectid = null)
    {
        $list_html = '';
        foreach ($tree as $value) {
            // 默认选择项
            if ($selectid == $value->scode) {
                $select = "selected='selected'";
            } else {
                $select = '';
            }
            $list_html .= "<option value='{$value->scode}' $select>{$this->blank}{$value->name}";
            // 子菜单处理
            if ($value->son) {
                $this->blank .= '　　';
                $list_html .= $this->makeSortSelect($value->son, $selectid);
            }
        }
        // 循环完后回归位置
        $this->blank = substr($this->blank, 0, - 6);
        return $list_html;
    }

    // 文章删除
    public function del()
    {
        // 执行批量删除
        if ($_POST) {
            if (! ! $list = post('list')) {
                $beforeAuditRows = $this->auditContentSnapshots($list);
                $deletedCount = $this->model->delContentList($list);
                if ($deletedCount) {
                    $this->model->delContentExtList($list);
                    $afterAuditRows = $this->auditContentSnapshots($list);
                    if (is_array($beforeAuditRows) && is_array($afterAuditRows)
                        && count($beforeAuditRows) === (int) $deletedCount && !$afterAuditRows) {
                        $events = array();
                        foreach ($beforeAuditRows as $beforeAudit) {
                            $events[] = $this->contentAuditEvent('content.deleted', $beforeAudit, null, '后台批量删除了内容。');
                        }
                        if ($events) \sh_admin_audit_append_batch($events);
                    }
                    $this->log('批量删除文章成功！');
                    sh_site_notice_success('批量删除成功！', - 1);
                } else {
                    $this->log('批量删除文章失败！');
                    sh_site_notice_error('批量删除失败！', - 1);
                }
            } else {
                sh_site_notice_alert_back('请选择要删除的内容！');
            }
        }
        
        if (! $id = get('id', 'int')) {
            error('传递的参数值错误！', - 1);
        }

        $beforeAudit = $this->auditContentSnapshot($id);
        if ($this->model->delContent($id)) {
            $this->model->delContentExt($id);
            if ($beforeAudit !== null) {
                $this->appendContentAudit('content.deleted', $beforeAudit, null, '后台删除了内容。');
            }
            $this->log('删除文章' . $id . '成功！');
            success('删除成功！', - 1);
        } else {
            $this->log('删除文章' . $id . '失败！');
            error('删除失败！', - 1);
        }
    }

    // 文章修改
    public function mod()
    {
        if (! ! $submit = post('submit')) {
            switch ($submit) {
                case 'sorting': // 修改列表排序
                    $listall = post('listall');
                    if ($listall) {
                        $sorting = post('sorting');
                        $auditEvents = array();
                        foreach ($listall as $key => $value) {
                            if ($sorting[$key] === '' || ! is_numeric($sorting[$key]))
                                $sorting[$key] = 255;
                            $beforeAudit = $this->auditContentSnapshot($value);
                            if ($this->model->modContent($value, "sorting=" . $sorting[$key]) && $beforeAudit !== null) {
                                $afterAudit = $this->auditContentSnapshot($value);
                                if ($afterAudit !== null && $beforeAudit !== $afterAudit) {
                                    $auditEvents[] = $this->contentAuditEvent('content.updated', $beforeAudit, $afterAudit, '后台修改了内容排序。', array('field' => 'sorting'));
                                }
                            }
                        }
                        if ($auditEvents) \sh_admin_audit_append_batch($auditEvents);
                        $this->log('修改内容排序成功！');
                        sh_site_notice_success('修改成功！', - 1);
                    } else {
                        sh_site_notice_alert_back('排序失败，无任何内容！');
                    }
                    break;
                case 'copy':
                    $list = post('list');
                    $scode = post('scode');
                    if (! $list) {
                        sh_site_notice_alert_back('请选择要复制的内容！');
                    }
                    if (! $scode) {
                        sh_site_notice_alert_back('请选择目标栏目！');
                    }
                    $receipts = [];
                    try {
                        $copied = $this->model->copyContent($list, $scode, $receipts);
                    } finally {
                        \sh_legacy_admin_content_audit($this->model, $receipts);
                    }
                    if ($copied) {
                        $this->log('复制内容成功！');
                        sh_site_notice_success('复制内容成功！', - 1);
                    } else {
                        sh_site_notice_alert_back('复制内容失败！');
                    }
                    break;
                case 'move':
                    $list = post('list');
                    $scode = post('scode');
                    if (! $list) {
                        sh_site_notice_alert_back('请选择要移动的内容！');
                    }
                    if (! $scode) {
                        sh_site_notice_alert_back('请选择目标栏目！');
                    }
                    
                    $beforeAuditRows = $this->auditContentSnapshots($list);
                    $movedCount = $this->model->modContent($list, "scode='" . $scode . "'");
                    if ($movedCount) {
                        $afterAuditRows = $this->auditContentSnapshots($list);
                        if (is_array($beforeAuditRows) && is_array($afterAuditRows)
                            && count($beforeAuditRows) === count($afterAuditRows)) {
                            $auditEvents = array();
                            foreach ($beforeAuditRows as $contentId => $beforeAudit) {
                                if (isset($afterAuditRows[$contentId]) && $beforeAudit !== $afterAuditRows[$contentId]) {
                                    $auditEvents[] = $this->contentAuditEvent('content.updated', $beforeAudit, $afterAuditRows[$contentId], '后台批量移动了内容栏目。', array('field' => 'scode'));
                                }
                            }
                            if (count($auditEvents) === (int) $movedCount && $auditEvents) {
                                \sh_admin_audit_append_batch($auditEvents);
                            }
                        }
                        $this->log('移动内容成功！');
                        sh_site_notice_success('移动内容成功！', - 1);
                    } else {
                        sh_site_notice_alert_back('移动内容失败！');
                    }
                    break;
                case 'baiduzz':
                    $list = post('list');
                    $urls = post('urls');
                    if (! $list) {
                        alert_back('请选择要推送的内容！');
                    }
                    // 依次推送
                    $domain = get_http_url();
                    if (! $token = $this->config('baidu_zz_token')) {
                        alert_back('请先到系统配置中填写百度普通收录推送token值！');
                    }
                    $api = "http://data.zz.baidu.com/urls?site=$domain&token=$token";
                    foreach ($list as $key => $value) {
                        $url = $domain . $urls[$value];
                        $this->log('百度普通收录推送：' . $url);
                        $post_urls[] = $url;
                    }
                    $result = post_baidu($api, $post_urls);
                    if (isset($result->error)) {
                        success('成功推送' . $result->success . '条，今天剩余可推送' . $result->remain . '条数!',-1);
                    } elseif (isset($result->success)) {
                        alert_back('成功推送' . $result->success . '条，今天剩余可推送' . $result->remain . '条数!');
                    } else {
                        alert_back('发生未知错误！');
                    }
                case 'baiduks':
                    $list = post('list');
                    $urls = post('urls');
                    if (! $list) {
                        alert_back('请选择要推送的内容！');
                    }
                    // 依次推送
                    $domain = get_http_url();
                    if (! $token = $this->config('baidu_ks_token')) {
                        alert_back('请先到系统配置中填写百度快速收录推送token值！');
                    }
                    $api = "http://data.zz.baidu.com/urls?site=$domain&token=$token&type=daily";
                    foreach ($list as $key => $value) {
                        $url = $domain . $urls[$value];
                        $this->log('百度快速收录推送：' . $url);
                        $post_urls[] = $url;
                    }
                    $result = post_baidu($api, $post_urls);
                    if (isset($result->error)) {
                        success('成功推送' . $result->success_daily . '条，今天剩余可推送' . $result->remain_daily . '条数!',-1);
                    } elseif (isset($result->success_daily)) {
                        alert_back('成功推送' . $result->success_daily . '条，今天剩余可推送' . $result->remain_daily . '条数!');
                    } else {
                        alert_back('发生未知错误！');
                    }
            }
        }
        
        if (! $id = get('id', 'int')) {
            error('传递的参数值错误！', - 1);
        }
        
        // 单独修改状态
        $field = get('field', 'var');
        if ($field === 'app_channel') {
            // Manual channel assignment must use the normal POST formcheck;
            // the legacy GET quick-edit links do not carry CSRF protection.
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !array_key_exists('value', $_POST)) {
                sh_site_notice_alert_back('请通过作品编辑表单修改 App 频道。');
            }
            if (!is_string($_POST['value']) && !is_int($_POST['value'])) {
                sh_site_notice_alert_back('请选择有效的 App 频道。');
            }
            $value = sh_app_channel_value($_POST['value'], -1);
            if (!$this->appChannelReady()) {
                sh_site_notice_alert_back('请先执行 App 频道字段升级。');
            }
            if (!in_array($value, array(0, 1, 2), true)) {
                sh_site_notice_alert_back('请选择有效的 App 频道。');
            }
            if (!$this->isAppNovel($id)) {
                sh_site_notice_alert_back('App 频道只能设置在小说作品上。');
            }
        } elseif ($field && !is_null($value = get('value', 'var'))) {
            $auditableStateFields = array('status', 'istop', 'isrecommend', 'isheadline');
            $beforeAudit = in_array($field, $auditableStateFields, true) ? $this->auditContentSnapshot($id) : null;
            if ($this->model->modContent($id, "$field='$value',update_user='" . session('username') . "'")) {
                if ($beforeAudit !== null) {
                    $afterAudit = $this->auditContentSnapshot($id);
                    if ($afterAudit !== null && isset($beforeAudit[$field], $afterAudit[$field]) && $beforeAudit[$field] !== $afterAudit[$field]) {
                        $this->appendContentAudit('content.state_changed', $beforeAudit, $afterAudit, '后台修改了内容状态或展示标志。', array('field' => $field));
                    }
                }
                $x=$_SERVER['HTTP_REFERER'];
                if(strstr($x,'f=inner')){
                    $x='';
                }else{
                    $x='1';
                }
                location(-1,$x);
            } else {
                alert_back('修改失败！');
            }
        }
        if ($field === 'app_channel') {
            $beforeAudit = $this->auditContentSnapshot($id, true);
            if ($this->model->modContent($id, "app_channel='$value',update_user='" . session('username') . "'")) {
                if ($beforeAudit !== null) {
                    $afterAudit = $this->auditContentSnapshot($id, true);
                    if ($afterAudit !== null && isset($beforeAudit['app_channel'], $afterAudit['app_channel'])
                        && $beforeAudit['app_channel'] !== $afterAudit['app_channel']) {
                        $this->appendContentAudit(
                            'content.state_changed',
                            $beforeAudit,
                            $afterAudit,
                            '后台修改了作品的 App 频道。',
                            array('field' => 'app_channel')
                        );
                    }
                }
                $x=$_SERVER['HTTP_REFERER'] ?? '';
                if(strstr($x,'f=inner')){
                    $x='';
                }else{
                    $x='1';
                }
                location(-1,$x);
            } else {
                alert_back('修改失败！');
            }
        }
        
        // 修改操作
        if ($_POST) {
            
            // 获取数据
            $scode = post('scode');
            $subscode = post('subscode');
            $title = post('title');
            $titlecolor = post('titlecolor');
            $subtitle = post('subtitle');
            $filename = post('filename');
            $author = post('author');
            $source = post('source') ?: '本站';
            $outlink = post('outlink');
            $date = post('date');
            $ico = post('ico');
            $pics = post('pics');
            $picstitle = post('picstitle');
            foreach($picstitle as $v){
                $xxx.=$v.',';
            }
            $picstitle=rtrim($xxx,',');
            // if (post('img_pics_src','array')) {
            //     $img_src = post('img_pics_src','array');
            //     $img_alt = post('img_pics_alt','array');
            //     $pics = array();
            //     foreach ($img_src as $key => $value) {
            //         $pics[$key]['src']=$img_src[$key];
            //         $pics[$key]['alt']=$img_alt[$key];                
            //     }
            //     $pics = serialize($pics);
            // }
            $content = post('content');
            $tags = str_replace('，', ',', post('tags'));
            $enclosure = post('enclosure');
            // $seotitle = post('seotitle');
            $keywords = post('keywords');
            $description = post('description');
            $status = post('status', 'int');
            $visits = post('visits', 'int', '', '', 0);
            $istop = post('istop', 'int', '', '', 0);
            $isrecommend = post('isrecommend', 'int', '', '', 0);
            $isheadline = post('isheadline', 'int', '', '', 0);
            
            $gid = post('gid', 'int') ?: 0;
            $gtype = post('gtype', 'int') ?: 4;
            $gnote = post('gnote');
            $appChannelReady = $this->appChannelReady() && array_key_exists('app_channel', $_POST);
            $appChannel = $appChannelReady ? $this->appChannelFromPost() : 0;
            if ($appChannelReady && !$this->isAppNovel($id)) {
                sh_site_notice_alert_back('App 频道只能设置在小说作品上。');
            }
            // $tpl = post('tpl');
            
            if (! $scode) {
                sh_site_notice_alert_back('内容分类不能为空！');
            }
            
            if (! $title) {
                sh_site_notice_alert_back('文章标题不能为空！');
            }
            
            if ($filename && ! preg_match('/^[a-zA-Z0-9\-]+$/', $filename)) {
                sh_site_notice_alert_back('内容URL名称只允许字母、数字、横线组成!');
            }
            
            // 自动提起前一百个字符为描述
            if (! $description && isset($_POST['content'])) {
                $description = escape_string(clear_html_blank(substr_both(strip_tags($_POST['content']), 0, 150)));
            }
            
            // 缩放缩略图
            if ($ico) {
                resize_img(ROOT_PATH . $ico, '', $this->config('ico.max_width'), $this->config('ico.max_height'));
            }
            
            // if ($filename) {
            //     while ($this->model->checkFilename($scode, $filename, "id<>$id")) {
            //         $filename = $filename . '-' . mt_rand(1, 20);
            //     }
            // }
            
            // 构建数据
            $data = array(
                'scode' => $scode,
                'subscode' => $subscode,
                'title' => $title,
                'titlecolor' => $titlecolor,
                'subtitle' => $subtitle,
                'filename' => $filename,
                'author' => $author,
                'source' => $source,
                'outlink' => $outlink,
                'date' => $date,
                'ico' => $ico,
                'pics' => $pics,
                'picstitle' => $picstitle,
                'content' => $content,
                'tags' => $tags,
                'enclosure' => $enclosure,
                // 'seotitle' => $seotitle,
                'keywords' => $keywords,
                'description' => clear_html_blank($description),
                'status' => $status,
                'visits' => $visits,
                'istop' => $istop,
                'isrecommend' => $isrecommend,
                'isheadline' => $isheadline,
                'gid' => $gid,
                'gtype' => $gtype,
                'gnote' => $gnote,
                // 'tpl' => $tpl,
                'update_user' => session('username')
            );
            if ($appChannelReady) {
                $data['app_channel'] = $appChannel;
            }
            
            // 执行添加
            $beforeAudit = $this->auditContentSnapshot($id, $appChannelReady);
            if ($this->model->modContent($id, $data)) {
                // 扩展内容修改
                foreach ($_POST as $key => $value) {
                    if (preg_match('/^ext_[\w\-]+$/', $key)) {
                        $temp = post($key);
                        if (is_array($temp)) {
                            $data2[$key] = implode(',', $temp);
                        } else {
                            $data2[$key] = str_replace("\r\n", '<br>', $temp);
                        }
                    }
                    if (preg_match('/^ext_pics_[\w\-]+$/', $key)) {
                        $img_src = post('img_pics_' . $key . '_src');
                        $img_alt = post('img_pics_' . $key . '_alt');
                        $img_desc = post('img_pics_' . $key . '_desc');
                        $data2[$key] = array();
                        foreach ($img_src as $key2 => $value2) {
                            $data2[$key][$key2]['src']=$img_src[$key2];
                            $data2[$key][$key2]['alt']=$img_alt[$key2];                
                            $data2[$key][$key2]['desc']=$img_desc[$key2];                
                        }
                        $data2[$key] = $img_src? serialize($data2[$key]) : '';
                    }
                }
                if (isset($data2)) {
                    if ($this->model->findContentExt($id)) {
                        $this->model->modContentExt($id, $data2);
                    } else {
                        $data2['contentid'] = $id;
                        $this->model->addContentExt($data2);
                    }
                }

                $afterAudit = $this->auditContentSnapshot($id, $appChannelReady);
                if ($beforeAudit !== null && $afterAudit !== null && $beforeAudit !== $afterAudit) {
                    $this->appendContentAudit('content.updated', $beforeAudit, $afterAudit, '后台修改了内容。');
                }
                
                $this->log('修改文章' . $id . '成功！');
                if (! ! $backurl = get('backurl')) {
                    sh_site_notice_success('修改成功！', base64_decode($backurl));
                } else {
                    sh_site_notice_success('修改成功！', url('/admin/Content/index/mcode/2'));
                }
            } else {
                if (sh_site_notice_requested()) {
                    sh_site_notice_error('未保存更改。');
                }
                location(- 1);
            }
        } else {
            // 调取修改内容
            $this->assign('mod', true);
            if (! $result = $this->model->getContent($id)) {
                error('编辑的内容已经不存在！', - 1);
            }
            $this->assign('content', $result);
            
            if (! $mcode = get('mcode', 'var')) {
                error('传递的模型编码参数有误，请核对后重试！');
            }

            // 模板文件
            $model = new ContentSortModel();
            $htmldir = $this->config('tpl_html_dir') ? '/' . $this->config('tpl_html_dir') : '';
            $this->assign('tpls', file_list(ROOT_PATH . current($this->config('tpl_dir')) . '/' . $model->getTheme() . $htmldir));
            
            // 文章分类
            $sort_model = model('admin.content.ContentSort');
            $sort_select = $sort_model->getListSelect($mcode);
            $this->assign('sort_select', $this->makeSortSelect($sort_select, $result->scode));
            $this->assign('subsort_select', $this->makeSortSelect($sort_select, $result->subscode));
            
            // 模型名称
            $this->assign('model_name', model('admin.content.Model')->getName($mcode));

            // 获取默认字段信息
            $content_field = model('admin.content.Model')->getModel($mcode)->fields;
            $fields = explode(',', $content_field);
            foreach( $fields as $k=>$v) {
                $field = explode('|', $v);
                $this->assign('field_'.$field[0], $field[1]);
            }

            if($mcode==18){
                $template='book.html';
            }else{
                $template='content.html';
            }
            
            // 扩展字段
            $this->assign('extfield', model('admin.content.ExtField')->getModelField($mcode));
            // 获取会员分组
            $this->assign('groups', model('admin.member.MemberGroup')->getSelect());
            $configs = model('admin.system.Config')->getList();
            $this->assign('configs', $configs);
            $this->assign('app_channel_ready', $this->appChannelReady());
            $this->display('content/'.$template);
        }
    }
}
