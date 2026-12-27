<?php
declare(strict_types=1);

namespace Shan\AdminV2;

/** The deployer pins the runtime, never a request. No recursion, user paths or session/config files. */
final class PageCache
{
    private const TARGETS=['cache'=>'html','complile'=>'php'];

    private static function configured(): ?string
    {
        $root=rtrim((string)getenv('ADMIN_V2_CACHE_RUNTIME'),'/');
        if (getenv('ADMIN_V2_CACHE_ENABLED')!=='1' || !str_starts_with($root,'/') || basename($root)!=='runtime'
            || realpath($root)!==$root || !is_dir($root)) return null;
        return $root;
    }

    private static function files(): array
    {
        $root=self::configured();
        if (!$root) throw new HttpException(503,'没有核准本站的缓存目录。');
        $files=[];
        foreach (self::TARGETS as $folder=>$ext) {
            $dir=$root.'/'.$folder;
            if (!file_exists($dir) && !is_link($dir)) continue;
            if (realpath($dir)!==$dir || !is_dir($dir) || !is_readable($dir) || !is_writable($dir)) {
                throw new HttpException(503,'缓存目录未就绪，请联系运维。');
            }
            foreach (new \FilesystemIterator($dir) as $file) {
                if (!preg_match('/^[a-f0-9]{32}\.'.$ext.'$/D',$file->getFilename()) || $file->isLink() || !$file->isFile()) continue;
                $name=$file->getPathname();
                if ($file->getRealPath()!==$name) throw new HttpException(409,'目录已变化。');
                $files[$name]=[$file->getInode(),$file->getMTime(),$file->getSize()];
                if (count($files)>2000) throw new HttpException(409,'超过 2000 个缓存文件，请改用离线维护。');
            }
        }
        ksort($files);
        return $files;
    }

    public static function preview(): ?array
    {
        if (!self::configured()) return null;
        try {
            $files=self::files();
            $pages=count(array_filter(array_keys($files),static fn(string $p)=>str_ends_with($p,'.html')));
            return ['pages'=>$pages,'templates'=>count($files)-$pages,'version'=>ConsoleOperation::version($files)];
        } catch (\Throwable) {
            return ['error'=>'缓存项过多或目录不可维护，请改用原运维流程。'];
        }
    }

    public static function refresh(ConsoleOperation $ops,array $user,array $input): array
    {
        if (!self::configured()) throw new HttpException(403,'缓存操作尚未开放。');
        if (array_diff(array_keys($input),['confirm','operationId','version'])) throw new HttpException(422,'不能指定缓存路径。');
        return $ops->run('CACHE',$user,$input,'system.cache.refresh','page_cache','1','',['system.read','system.cache'],
            static function() use ($input) {
                $files=self::files();
                ConsoleOperation::compare($files,$input['version'] ?? null);
                if (!$files) throw new HttpException(409,'没有可刷新项目。');
                foreach ($files as $name=>$expected) {
                    clearstatcache(true,$name);
                    $stat=@lstat($name);
                    if (realpath($name)!==$name || !$stat || is_link($name) || !is_file($name)
                        || [$stat['ino'],$stat['mtime'],$stat['size']]!==$expected || !@unlink($name)) {
                        // Some entries may already have been invalidated: leave an open operation, never report rejection.
                        throw new \RuntimeException('cache_changed');
                    }
                    if (str_ends_with($name,'.php') && function_exists('opcache_invalidate')) @opcache_invalidate($name,true);
                }
                return ['after'=>['invalidated'=>count($files)]];
            });
    }
}
