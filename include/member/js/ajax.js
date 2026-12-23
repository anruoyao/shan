function GetXmlHttpObject() {
    var xmlHttp = null;
    if (window.ActiveXObject) {
        try {
            xmlHttp = new ActiveXObject('Microsoft.XMLHttp');
        } catch (e) {
            xmlHttp = new ActiveXObject('Msxml2.XMLHTTP');
        }
    } else if (window.XMLHttpRequest) {
        xmlHttp = new XMLHttpRequest();
    }
    return xmlHttp;
}

function x_get(URL, OBJ, XID, ELSE, BODY) {
    URL = URL + '&ttt=' + (new Date).getTime();
    var xmlHttp = null;
    xmlHttp = GetXmlHttpObject();
    if (xmlHttp == null) { alert('Browser does not support HTTP Request!'); return false; }
    xmlHttp.onreadystatechange = function() {
        if (xmlHttp.readyState == 4 && (xmlHttp.status == 200 || BODY)) {
            var cDATA = xmlHttp.status == 200 ? xmlHttp.responseText : '';
            var historyDelete = XID === 'DEL_look' || XID === 'DEL_all_look';
            if ((BODY && !/^[1-9][0-9]*$/.test(cDATA.trim())) ||
                (historyDelete && !BODY && !cDATA.endsWith('{697}ok'))) {
                cDATA = '';
            }
            if (cDATA) {
                $id(OBJ) ? $id(OBJ).innerHTML = cDATA : '';
                if (XID.indexOf('DEL') > -1) {
                    if (XID.indexOf('look') > -1 && !BODY) {
                        var arr = cDATA.split('{697}');
                        if (arr[1] !== 'ok') return;
                        setcookie('Readed', arr[0]);
                        var prefix = 'shbook:reading-progress:guest:';
                        try {
                            if (XID === 'DEL_all_look') {
                                for (var i = localStorage.length - 1; i >= 0; i--) {
                                    var key = localStorage.key(i);
                                    if (key.indexOf(prefix) === 0) localStorage.removeItem(key);
                                }
                            } else {
                                localStorage.removeItem(prefix + ELSE);
                            }
                        } catch (error) {
                            // 浏览器可能禁用了本地存储。
                        }
                    }
                    var d = $id('delbox' + ELSE);
                    var t = $id('title' + ELSE);
                    d.href = "javascript:";
                    if (XID.indexOf('all') > -1) {
                        d.innerHTML = '已清空';
                        setTimeout(function() {
                            location.reload();
                        }, 500);
                    } else {
                        d.innerHTML = '已删除';
                        t.style.textDecoration = 'line-through';
                        t.style.color = '#f53';
                        if (XID.indexOf('fav') > -1) {
                            setcookie('addCollect' + ELSE, '');
                        }
                        if (XID.indexOf('look') > -1) {
                            setcookie('look' + ELSE, '');
                        }
                        if (XID.indexOf('good') > -1 || XID.indexOf('bad') > -1) {
                            setcookie('addGood' + ELSE, '');
                            setcookie('addBad' + ELSE, '');
                        }
                    }
                }
                if (XID == 'minlist') {
                    $id('minlist').innerHTML = cDATA;
                }
                if (XID == 'biglist') {
                    $id('biglist').innerHTML = cDATA;
                }
            } else {
                if (XID.indexOf('DEL') > -1) {
                    var a = $id('delbox' + ELSE);
                    a.innerHTML = '失败...';
                    setTimeout(function() {
                        a.innerHTML = XID === 'DEL_yc' ? '删除' : (XID === 'DEL_all_yc' ? '清空所有记录' : '删除记录');
                    }, 500);
                }
                if (XID == 'minlist' || XID == 'biglist') {
                    $id('minlist').innerHTML = '<p class="nolist">数据有误，请稍后重试...</p>';
                }
            }
        }
    }
    xmlHttp.open(BODY ? 'POST' : 'GET', URL, true);
    if (BODY) {
        xmlHttp.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    }
    xmlHttp.send(BODY || null);
}

function MissData(my, id) {
    if (id == undefined) {
        id = '';
    }
    var protectedDelete = my === 'DEL_yc' || my === 'DEL_all_yc' ||
        my === 'DEL_cmt' || my === 'DEL_all_cmt' || my === 'DEL_re' || my === 'DEL_all_re';
    var accountHistoryDelete = (my === 'DEL_look' || my === 'DEL_all_look') && typeof authorCsrfToken !== 'undefined';
    if (protectedDelete && (typeof authorCsrfToken !== 'string' || !authorCsrfToken)) {
        alert('请刷新页面后重试！');
        return;
    }
    $id('delbox' + id).innerHTML = '删除中...';
    var url = 'include/member/ajax.php?my=' + my;
    if (protectedDelete || accountHistoryDelete) {
        var body = 'id=' + encodeURIComponent(id) + '&author_csrf_token=' + encodeURIComponent(authorCsrfToken);
        x_get(url, '', my, id, body);
        return;
    }
    url += '&id=' + id;
    if (my.indexOf('look') > -1) {
        var Readed = getcookie('Readed');
        url += '&lc=' + Readed;
    }
    x_get(url, '', my, id);
}

function wb(sid) {
    var x = top.location.href;
    x = sid + '{x}' + x;
    url = 'include/member/ajax.php?my=wb&sid=' + x;
    x_get(url);
}

function minlist() {
    var Readed = getcookie('Readed');
    url = 'include/member/ajax.php?my=minlist&Readed=' + Readed;
    x_get(url, '', 'minlist');
}

function biglist(page) {
    var Readed = getcookie('Readed');
    url = 'include/member/ajax.php?my=biglist&Readed=' + Readed + '&page=' + page;
    x_get(url, '', 'biglist');
}
