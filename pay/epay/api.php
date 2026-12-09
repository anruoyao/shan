<?php

function epay_gateway()
{
	global $pay_appid, $pay_appsecret;
	return new EpayCore(array('apiurl' => 'https://zpayz.cn/', 'pid' => $pay_appid, 'key' => $pay_appsecret));
}

class EpayCore
{
	private $pid;
	private $key;
	private $submit_url;
	private $mapi_url;
	private $api_url;
	private $sign_type='MD5';

	function __construct($config){
		$this->pid=$config['pid'];
		$this->key=$config['key'];
		$this->submit_url=$config['apiurl'].'submit.php';
		$this->mapi_url=$config['apiurl'].'mapi.php';
		$this->api_url=$config['apiurl'].'api.php';
	}

	// 发起支付（页面跳转）
	public function pagePay($param_tmp, $button='正在跳转'){
		$param=$this->buildRequestParam($param_tmp);

		$html='<form id="dopay" action="'.$this->submit_url.'" method="post">';
		foreach ($param as $k=>$v) {
			$html.='<input type="hidden" name="'.$k.'" value="'.htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"/>';
		}
		$html .='<input type="submit" value="'.$button.'"></form><script>document.getElementById("dopay").submit();</script>';

		return $html;
	}

	// 发起支付（获取链接）
	public function getPayLink($param_tmp){
		$param=$this->buildRequestParam($param_tmp);
		$url=$this->submit_url.'?'.http_build_query($param);
		return $url;
	}

	// 发起支付（API接口）
	public function apiPay($param_tmp){
		$param=$this->buildRequestParam($param_tmp);
		$response=$this->getHttpResponse($this->mapi_url, http_build_query($param));
		$arr=json_decode($response, true, 512, JSON_BIGINT_AS_STRING);
		return $arr;
	}

	// 异步回调验证
	public function verifyNotify(){
		if (!$this->key || !is_string($_GET['sign'] ?? null) || ($_GET['sign_type'] ?? 'MD5') !== 'MD5') {
			return false;
		}
		foreach ($_GET as $value) {
			if (!is_string($value)) {
				return false;
			}
		}
		return hash_equals($this->getSign($_GET), $_GET['sign']);
	}

	// 同步回调验证
	public function verifyReturn(){
		return $this->verifyNotify();
	}

	// 查询订单支付状态
	public function orderStatus($trade_no){
		$result=$this->queryOrder($trade_no);
		if(($result['status'] ?? null)==1){
			return true;
		}else{
			return false;
		}
	}

	// 查询订单
	public function queryOrder($trade_no, $merchantOrder = false){
		$url=$this->api_url.'?'.http_build_query(array(
			'act' => 'order',
			'pid' => $this->pid,
			'key' => $this->key,
			($merchantOrder ? 'out_trade_no' : 'trade_no') => $trade_no
		));
		$response=$this->getHttpResponse($url);
		$arr=json_decode($response, true, 512, JSON_BIGINT_AS_STRING);
		return is_array($arr) ? $arr : null;
	}

	// 订单退款
	public function refund($trade_no, $money){
		$url=$this->api_url.'?act=refund';
		$post=http_build_query(array(
			'pid' => $this->pid,
			'key' => $this->key,
			'trade_no' => $trade_no,
			'money' => $money
		));
		$response=$this->getHttpResponse($url, $post);
		$arr=json_decode($response, true, 512, JSON_BIGINT_AS_STRING);
		return is_array($arr) ? $arr : null;
	}

	private function buildRequestParam($param){
		$mysign=$this->getSign($param);
		$param['sign']=$mysign;
		$param['sign_type']=$this->sign_type;
		return $param;
	}

	// 计算签名
	private function getSign($param){
		ksort($param);
		reset($param);
		$signstr='';

		foreach($param as $k => $v){
			if($k != "sign" && $k != "sign_type" && (string) $v !== ''){
				$signstr .=$k.'='.$v.'&';
			}
		}
		$signstr=substr($signstr,0,-1);
		$signstr .=$this->key;
		$sign=md5($signstr);
		return $sign;
	}

	// 请求外部资源
	private function getHttpResponse($url, $post=false, $timeout=10){
		if (!function_exists('curl_init')) {
			return '';
		}
		$ch=curl_init($url);
		if ($ch === false) {
			return '';
		}
		curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(5, $timeout));
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
		$httpheader[]="Accept: */*";
		$httpheader[]="Accept-Language: zh-CN,zh;q=0.8";
		$httpheader[]="Connection: close";
		curl_setopt($ch, CURLOPT_HTTPHEADER, $httpheader);
		curl_setopt($ch, CURLOPT_HEADER, false);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
		if($post){
			curl_setopt($ch, CURLOPT_POST, true);
			curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
		}
		$response=curl_exec($ch);
		$status=curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);
		return is_string($response) && $status >= 200 && $status < 300 ? $response : '';
	}
}
?>