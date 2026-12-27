<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use Throwable;

/** Deliberately not a public file manager. An operator maps this directory as static WebP only. */
final class MediaDesk
{
    private const PREFIX = '/static/upload/v2-media/';
    private const LIMIT = 4194304;

    public function __construct(private PDO $db, private Rbac $rbac, private Audit $audit)
    {
    }

    private static function directory(): ?string
    {
        $dir = rtrim((string)getenv('ADMIN_V2_MEDIA_DIR'),'/');
        if (getenv('ADMIN_V2_MEDIA_ENABLED')!=='1' || !function_exists('imagewebp')
            || !str_ends_with($dir,'/v2-media') || realpath($dir)!==$dir || !is_dir($dir)
            || !is_writable($dir) || (fileperms($dir) & 0002) !== 0) return null;
        return $dir;
    }

    public function page(array $user,array $input): array
    {
        $this->rbac->requirePermission($user,'media.read');
        $page=MemberDesk::pageNumber($input);
        $word=MemberDesk::keyword($input);
        $where=' FROM ay_v2_media WHERE ready=1';
        $args=[];
        if ($word!=='') {
            $where.=" AND (caption LIKE ? ESCAPE '!' OR id=?)";
            $args=['%'.MemberDesk::prefix($word),ctype_digit($word)?$word:0];
        }
        $total=(int)ConsoleOperation::query($this->db,'SELECT COUNT(*)'.$where,$args)->fetchColumn();
        $rows=ConsoleOperation::query($this->db,'SELECT id,file_key,caption,width,height,bytes,created_at+INTERVAL 8 HOUR AS created'
            .$where.' ORDER BY id DESC LIMIT 20 OFFSET '.(($page-1)*20),$args)->fetchAll();
        foreach ($rows as &$row) {
            $row['path']=self::path($row['file_key']);
            unset($row['file_key']);
        }
        unset($row);
        return ['records'=>$rows,'current'=>$page,'total'=>$total,'size'=>20,
            'upload'=>self::directory()!==null && $this->rbac->allows((int)$user['id'],'media.upload')];
    }

    private static function path(string $key): string
    {
        if (!preg_match('/^[0-9a-f]{32}$/D',$key)) throw new HttpException(409,'素材记录异常。');
        return self::PREFIX.$key.'.webp';
    }

    public static function confirmed(PDO $db,string $path): bool
    {
        if (!str_starts_with($path,self::PREFIX)) return false;
        $key = substr($path,strlen(self::PREFIX),32);
        return preg_match('/^[0-9a-f]{32}$/D',$key)===1 && self::path($key)===$path
            && (bool)ConsoleOperation::query($db,'SELECT 1 FROM ay_v2_media WHERE ready=1 AND file_key=?',[$key])->fetchColumn();
    }

    public static function encode(string $source): array
    {
        if ($source==='' || strlen($source)>self::LIMIT) throw new HttpException(413,'文件大小需在 4 MiB 以内。');
        $info=@getimagesizefromstring($source);
        if (!$info || !in_array($info[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG,IMAGETYPE_WEBP],true)
            || min($info[0],$info[1])<1 || max($info[0],$info[1])>4096 || $info[0]*$info[1]>6000000) {
            throw new HttpException(422,'仅接收 JPEG、PNG 和静态 WebP，最长边 4096 像素、总计不超过 600 万像素。');
        }
        $image=@imagecreatefromstring($source);
        if (!$image || !imagepalettetotruecolor($image)) throw new HttpException(422,'图片解码失败，请检查格式。');
        imagesavealpha($image,true);
        ob_start();
        try {
            $ok=@imagewebp($image,null,90);
            $bytes=ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$ok || !is_string($bytes) || $bytes==='' || strlen($bytes)>self::LIMIT || !@getimagesizefromstring($bytes)) {
            throw new HttpException(422,'重新编码失败或成品过大。');
        }
        return [$bytes,$info[0],$info[1]];
    }

    public function upload(array $user,array $data,array $files): array
    {
        foreach (['media.read','media.upload'] as $permission) $this->rbac->requirePermission($user,$permission);
        $dir=self::directory() ?? throw new HttpException(503,'图片发布未启用。');
        $file=$files['image'] ?? [];
        $caption=$data['caption'] ?? '';
        if (($data['confirm'] ?? '')!=='1' || !is_string($caption) || trim($caption)==='' || mb_strlen($caption)>80
            || !mb_check_encoding($caption,'UTF-8') || preg_match('/[<>\p{C}]/u',$caption) || count($files)!==1
            || ($file['error'] ?? -1)!==UPLOAD_ERR_OK || $file['size']>self::LIMIT || !is_uploaded_file($file['tmp_name'])) {
            throw new HttpException(422,'需确认公开发布，填写 1–80 字标题并选择一张 4 MiB 以内的图片。');
        }
        [$bytes,$width,$height]=self::encode((string)file_get_contents($file['tmp_name'],false,null,0,self::LIMIT+1));
        $key=bin2hex(random_bytes(16));
        $target=$dir.'/'.$key.'.webp';
        $checksum=hash('sha256',$bytes);
        $event=['actor_type'=>'admin','actor_id'=>(string)$user['id'],'actor_label'=>$user['display_name'],'object_type'=>'media'];
        $this->db->beginTransaction();
        try {
            $current=$this->rbac->lockActiveWriteActor($user,'media.read','media.upload');
            $event['actor_roles']=$current['roles'];
            $count=ConsoleOperation::query($this->db,'SELECT id FROM ay_v2_media WHERE actor=? AND created_at>UTC_TIMESTAMP()-INTERVAL 1 DAY LIMIT 100 FOR UPDATE',[$user['id']])->fetchAll();
            if (count($count)>=100) throw new HttpException(429,'已达每日图片发布限额。');
            ConsoleOperation::query($this->db,'INSERT INTO ay_v2_media(file_key,caption,actor,width,height,bytes,checksum,created_at)
                VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP(6))',[$key,trim($caption),$user['id'],$width,$height,strlen($bytes),$checksum]);
            $id=$event['object_id']=$this->db->lastInsertId();
            $this->audit->append($event+['action'=>'media.upload.intent','result'=>'pending','description'=>'登记公开图片发布。']);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        // Exclusive creation; never overwrite an existing file or accept a name from the browser.
        try {
            $this->db->beginTransaction();
            $current=$this->rbac->lockActiveWriteActor($user,'media.read','media.upload');
            $event['actor_roles']=$current['roles'];
            $stream=@fopen($target,'xb');
            if (!$stream) throw new \RuntimeException('Media stream unavailable');
            try {
                $ok=fwrite($stream,$bytes)===strlen($bytes) && fflush($stream);
            } finally {
                fclose($stream);
            }
            if (!$ok || !hash_equals($checksum,(string)hash_file('sha256',$target))) throw new \RuntimeException('Media verification failed');
            ConsoleOperation::query($this->db,'UPDATE ay_v2_media SET ready=1 WHERE id=?',[$id]);
            $this->audit->append($event+['action'=>'media.upload','description'=>'已发布重新编码的公开图片。',
                'after'=>['width'=>$width,'height'=>$height,'bytes'=>strlen($bytes)]]);
            $this->db->commit();
            return ['id'=>$id,'path'=>self::path($key)];
        } catch (Throwable) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw new HttpException(503,"图片 #$id 发布结果待核实，请联系运维核对登记和文件。请勿重复上传。");
        }
    }
}
