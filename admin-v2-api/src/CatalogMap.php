<?php
declare(strict_types=1);

namespace Shan\AdminV2;

/** Closed resource definitions. These are the only SQL identifiers used by the desk.
 * A field without a kind is read-only. No request may supply a model, column or route. */
final class CatalogMap
{
    public static function definitions(): array
    {
        static $map;
        if (isset($map)) {
            return $map;
        }
        $seo = ['title'=>['页面标题','text',255], 'keywords'=>['关键词','text',200], 'description'=>['描述','memo',500]];
        $status = ['status'=>['启用','switch']];
        $sorting = ['sorting'=>['排序','number']];
        $group = ['gid'=>['分组编号','positive']];
        $area = ['area'=>true];
        $timestamps = ['stamps'=>true];
        $mutable = ['edit'=>'mod'];
        $crud = ['create'=>'add','edit'=>'mod','delete'=>'del'];
        $map = [
            'site'=>['网站信息','site','Site','ay_site',[
                'title'=>['网站名称','text',255,true],'domain'=>['网站域名'],'subtitle'=>['网站标题','text',255],
                'keywords'=>['关键词','memo',500],'description'=>['描述','memo',500],
                'icp'=>['备案区文案','memo',500],'copyright'=>['版权区文案','memo',500],'theme'=>['模板主题'],'logo'=>['站点标志','image',100],
            ],'note'=>'域名、主题、脚本及含代码的字段不在此处更改。保留旧版备案区与版权区的实际用途。']+$area+$mutable,
            'company'=>['企业信息','site','Company','ay_company',[
                'name'=>['企业名称','text',100,true],'address'=>['地址','text',200],'postcode'=>['邮编','text',6],
            ]]+$area+$mutable,
            'categories'=>['栏目与分类','catalog','ContentSort','ay_content_sort',[
                'name'=>['栏目名称','text',100,true],'scode'=>['栏目编号'],'pcode'=>['父栏目'],'mcode'=>['模型'],
                'filename'=>['网址名称'],'subname'=>['副标题','text',200],
            ]+$status+$sorting+$seo,'create'=>'add', 'note'=>'新小说栏目继承所选同区栏目的模板和访问条件，默认停用。已有栏目的父级和网址保持不变。']+$area+$timestamps+$mutable,
            'topics'=>['专题','catalog','Zt','ay_zt',[
                'name'=>['专题名称','text',100,true],'pcode'=>['父专题'],'filename'=>['网址名称'],
            ]+$sorting+$status+$seo, 'primary'=>'scode','note'=>'新专题默认停用。仅能删除停用且无关联的空专题，不会级联删除。']+$crud,
            'pages'=>['单页','catalog','Single','ay_content',[
                'title'=>['标题'],'scode'=>['栏目'],'filename'=>['网址名称'],
                'status'=>['状态'],'keywords'=>['关键词'],'description'=>['简介'],
            ],'index'=>'index/mcode/1','note'=>'仅维护单页模型 1。复杂排版、栏目地址与访问条件均保留原样。']+$area,
            'articles'=>['其他 CMS 内容','catalog','Content','ay_content',[
                'title'=>['标题'],'mcode'=>['模型'],'scode'=>['栏目'],'status'=>['状态'],'filename'=>['网址名称'],
            ],'note'=>'只处理已启用的普通文章模型；新稿与副本默认下架。小说请在作品管理维护。']+$area,
            'labels'=>['自定义标签','catalog','Label','ay_label',[
                'description'=>['说明'],'name'=>['标识'],'type'=>['类型'],'value'=>['标签内容','memo',500],
            ],'edit'=>'index','create'=>'add','note'=>'只编辑纯文本、开关和多行文字。其他类型请沿用旧后台。']+$timestamps,
            'types'=>['类型字典','catalog','Type','ay_type',[
                'name'=>['类型名称'],'tcode'=>['类型编码'],'item'=>['类型项','text',30,true],'value'=>['值'],
            ]+$sorting,'create'=>'add','delete'=>'del','note'=>'新增时填入字典编码与项值。编号 1–6 为保留项，不能删除。']+$timestamps+$mutable,
            'links'=>['友情链接','assets','Link','ay_link',[
                'name'=>['站点名称','text',50,true],'link'=>['地址','link',100,true], 'logo'=>['Logo 图路径','image',100],
            ]+$group+$sorting]+$crud+$area+$timestamps,
            'slides'=>['轮播图','assets','Slide','ay_slide',[
                'title'=>['主标题','text',50],'subtitle'=>['副标题','text',100], 'pic'=>['图片路径','image',100,true],
                'link'=>['跳转地址','link',100],
            ]+$group+$sorting]+$crud+$area+$timestamps,
            'ads'=>['广告位','assets','Ad','ay_ad',[
                'adname'=>['名称'],'adtype'=>['投放端'],'adstatus'=>['启用','switch'],
            ],'edit'=>'status','note'=>'原有脚本只可启停；普通素材可另行授权制作，脚本和代码不会返回浏览器。'],
            'promotion'=>['推广链接','assets','Tg','ay_tg',[
                'link'=>['链接','link',255,true],'visits'=>['访问次数'],'update_time'=>['最近更新'],
            ]+$status,'edit'=>'edit','create'=>'add','delete'=>'del','note'=>'只能移除停用且无访问、无金币流水的链接。已使用的推广请停用保留。'],
            'rewards'=>['推广金币流水','orders','Tg','ay_tg_jinbi',[
                'tgid'=>['推广编号'],'jinbi'=>['金币'],'je'=>['关联金额（元）'],'update_time'=>['记录时间'],
            ],'index'=>'jinbi','note'=>'只读。隐藏订单号及用户身份，不调整余额与提现权限。'],
            'links-in-text'=>['文章内链','assets','Tags','ay_tags',[
                'name'=>['关键词','text',50,true],'link'=>['地址','link',200,true],
            ]]+$crud+$area+$timestamps,
            'keywords'=>['关键词库','assets','Tags','ay_jin',['key'=>['关键词','text',100,true]],'note'=>'同组用逗号分隔，原站按编号倒序随机替换。预览仅列出候选。']+$crud,
            'replace'=>['替换规则','assets','Tags','ay_rep',[
                'key1'=>['匹配文字','text',100,true],'key2'=>['替换文字','text',100,true],
            ],'note'=>'仅维护词库，不重写历史正文，不运行采集任务。']+$crud,
            'app'=>['App 版本','app','App','ay_app_version',[
                'version_name'=>['版本号','text',20,true],'version_code'=>['版本序号','positive'],
                'download_url'=>['下载地址','download',255,true],'changelog'=>['更新说明','memo',4000],
                'force_update'=>['强制更新','switch'],
            ]+$status,'create'=>'add','edit'=>'edit','delete'=>'del','note'=>'客户端使用启用版本中的最高版本序号。仅可移除已停用版本的记录，不删除安装包。下载域名须已核准。'],
            'groups'=>['会员分组','schema','MemberGroup','ay_member_group',[
                'gname'=>['组名','text',100,true],'gcode'=>['编码'],'description'=>['分组说明','memo',200],
                'lscore'=>['最低积分'],'uscore'=>['最高积分'],'status'=>['状态'],
            ],'note'=>'仅维护名称与说明。等级编码、积分和权限不随名称调整。']+$timestamps+$mutable,
            'member-fields'=>['会员扩展字段','schema','MemberField','ay_member_field',[
                'description'=>['描述','text',30,true],'name'=>['字段'],'length'=>['长度'],'required'=>['必填'],'status'=>['状态'],
            ]+$sorting]+$timestamps+$mutable,
            'models'=>['内容模型','schema','Model','ay_model',[
                'name'=>['模型','text',50,true],'mcode'=>['编号'],'type'=>['类型'],'urlname'=>['URL 名称'],'status'=>['状态'],
            ]]+$timestamps+$mutable,
            'fields'=>['内容扩展字段','schema','ExtField','ay_extfield',[
                'description'=>['描述','text',30,true],'name'=>['字段'],'mcode'=>['所属模型'],'type'=>['类型'],
            ]+$sorting]+$mutable,
            'forms'=>['自定义表单','schema','Form','ay_form',['form_name'=>['名称','text',30,true],'fcode'=>['编号']]]+$timestamps+$mutable,
            'form-fields'=>['表单字段','schema','Form','ay_form_field',[
                'description'=>['描述','text',30,true],'fcode'=>['所属表单'],'name'=>['名称'],'length'=>['长度'],'required'=>['必填'],
            ]+$sorting]+$timestamps+$mutable,
            'messages'=>['留言审核','catalog','Message','ay_message',[
                'content'=>['留言内容'],'recontent'=>['站方回复','memo',500],'status'=>['启用','switch'],'create_time'=>['留言时间'],
            ],'note'=>'只展示留言内容，不返回联系人、电话、网络地址或设备。']+$area+$timestamps+$mutable,
            'jobs'=>['采集任务','system','cj','ay_697_cj',[
                'name'=>['任务名'],'scode'=>['栏目'],'status'=>['状态'],'cjcur'=>['进度'],'rule'=>['规则号'],
            ],'primary'=>'cid','note'=>'只显示状态，不载入采集网址、规则正文或发起远程执行。'],
        ];
        return $map;
    }
}
