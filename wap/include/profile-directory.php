<?php
// 仅存放已同意对外展示的编辑资料。默认留空，旧站更新无需配置或改库。
// editors 的键为原责编 ucode；name 为公开编辑名，bio 为公开简介，avatar 为图片地址，team 为组 ID。
// teams 的键为组 ID；name、bio、avatar 为公开资料。不能在这里填写密码、联系方式或后台账号信息。
return array('editors' => array(), 'teams' => array());
