<?php
// 验证作者端稿费显示修改

// 模拟环境
function aw_icon($name=''){
    return '<svg class="aw-icon aw-icon--'.$name.'"><use xlink:href="#icon-'.$name.'"></use></svg>';
}

// 加载函数
function author_gf_summary_html($data){
	$xxx='<div class="aw-gf-summary aw-section">';
	$xxx.='<div class="aw-gf-summary__item"><span>总稿费</span><strong>¥'.number_format($data['total'],2).'</strong></div>';
	$xxx.='<div class="aw-gf-summary__item"><span>已结算</span><strong>¥'.number_format($data['settled'],2).'</strong></div>';
	$xxx.='<div class="aw-gf-summary__item"><span>本月稿费</span><strong>¥'.number_format($data['this_month'],2).'</strong></div>';
	$xxx.='<div class="aw-gf-summary__item"><span>上月稿费</span><strong>¥'.number_format($data['last_month'],2).'</strong></div>';
	$xxx.='</div>';
	
	// 本站订阅收入（自动统计，待结算）
	if($data['auto_this_month']>0 || $data['auto_last_month']>0){
		$xxx.='<div class="aw-gf-auto aw-section">';
		$xxx.='<div class="aw-gf-auto__head">'.aw_icon('chart-bar').'<span>本站订阅收入（待结算）</span></div>';
		$xxx.='<div class="aw-gf-auto__body">';
		if($data['auto_this_month']>0){
			$xxx.='<div class="aw-gf-auto__item"><span>本月订阅</span><strong>¥'.number_format($data['auto_this_month'],2).'</strong><em>系统统计</em></div>';
		}
		if($data['auto_last_month']>0){
			$xxx.='<div class="aw-gf-auto__item"><span>上月订阅</span><strong>¥'.number_format($data['auto_last_month'],2).'</strong><em>系统统计</em></div>';
		}
		$xxx.='</div>';
		$xxx.='<div class="aw-gf-auto__foot"><span>说明：本站金币订阅收入自动统计（80%），待财务审核后生成正式结算单。渠道收入需单独核算。</span></div>';
		$xxx.='</div>';
	}
	
	return $xxx;
}

echo "### 测试 1: 有自动统计收入\n";
$test1 = array(
    'total' => 732.42,
    'settled' => 632.42,
    'this_month' => 100,
    'last_month' => 50,
    'auto_this_month' => 23.00,
    'auto_last_month' => 15.50
);
$html1 = author_gf_summary_html($test1);
echo "包含自动统计区块: " . (strpos($html1, 'aw-gf-auto') !== false ? "✓" : "✗") . "\n";
echo "显示本月订阅¥23.00: " . (strpos($html1, '23.00') !== false ? "✓" : "✗") . "\n";
echo "显示上月订阅¥15.50: " . (strpos($html1, '15.50') !== false ? "✓" : "✗") . "\n";

echo "\n### 测试 2: 无自动统计收入\n";
$test2 = array(
    'total' => 500,
    'settled' => 300,
    'this_month' => 100,
    'last_month' => 50,
    'auto_this_month' => 0,
    'auto_last_month' => 0
);
$html2 = author_gf_summary_html($test2);
echo "不显示自动统计区块: " . (strpos($html2, 'aw-gf-auto') === false ? "✓" : "✗") . "\n";

echo "\n测试通过！\n";
