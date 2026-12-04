<?php
return array(
    // URL地址路由，如：// 'home/index' => 'home/index/index'
    'url_route' => array(
        
        'admin/Ad' => 'admin/system.Ad',
        'admin/App' => 'admin/system.App',
        'admin/Sort' => 'admin/system.Sort',
        'admin/File' => 'admin/system.File',
        'admin/Cj' => 'admin/system.Cj',
        'admin/Zt' => 'admin/content.Zt',
        'admin/Tj' => 'admin/system.Tj',
        'admin/Tg' => 'admin/system.Tg',

        // =======管理端路由============
        // 系统模块路由
        'admin/Area' => 'admin/system.Area',
        'admin/Menu' => 'admin/system.Menu',
        'admin/Role' => 'admin/system.Role',
        'admin/User' => 'admin/system.User',
        'admin/Type' => 'admin/system.Type',
        'admin/Syslog' => 'admin/system.Syslog',
        'admin/Database' => 'admin/system.Database',
        'admin/Config' => 'admin/system.Config',
        'admin/Upgrade' => 'admin/system.Upgrade',
        
        // 内容发布模块路由
        'admin/Site' => 'admin/content.Site',
        'admin/Company' => 'admin/content.Company',
        'admin/Label' => 'admin/content.Label',
        'admin/Model' => 'admin/content.Model',
        'admin/ExtField' => 'admin/content.ExtField',
        'admin/ContentSort' => 'admin/content.ContentSort',
        'admin/Content' => 'admin/content.Content',
        'admin/Single' => 'admin/content.Single',
        'admin/Message' => 'admin/content.Message',
        'admin/Slide' => 'admin/content.Slide',
        'admin/Link' => 'admin/content.Link',
        'admin/Form' => 'admin/content.Form',
        'admin/Tags' => 'admin/content.Tags',
        
        // 会员模块
        'admin/MemberGroup' => 'admin/member.MemberGroup',
        'admin/MemberField' => 'admin/member.MemberField',
        'admin/Member' => 'admin/member.Member',
        'admin/MemberComment' => 'admin/member.MemberComment',
        
        // 前台及接口路径统一小写URL
        // =======前台路由============
        'home/sitemap.xml' => 'home/Sitemap/index', // 站点地图1
        'home/sitemap' => 'home/Sitemap/index', // 站点地图2
                                                
        // =======接口路由============
        'api/list' => 'api/list/index/scode',
        'api/content' => 'api/content/index/id',
        'api/about' => 'api/about/index/scode',
        'api/search' => 'api/search/index'
    
    )
);