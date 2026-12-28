<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;

/** Ordinary paragraphs are edited as text. Styled passages expose only text spans;
 * their safe legacy tags and properties stay on the server, not in the request. */
final class ChapterProof
{
    public const MAX_BYTES = 262144;
    private const CACHE_LENGTHS = [35,46,48]; // sbyouNet_Body uses the stored byte length as a legacy discriminator.
    private const BASIC = '~</?(?:p|div)\s*>|<br\s*/?>~i';

    public static function view(string $html): array
    {
        if (self::reference($html)) return ['body'=>'','reason'=>'这是采集或文件引用章节，不能当作站内正文编辑。'];
        if (!mb_check_encoding($html,'UTF-8')) return ['body'=>'','reason'=>'旧稿编码异常，请在旧后台核对。'];
        $body=self::display(mb_strcut($html,0,self::MAX_BYTES,'UTF-8'));
        if (strlen($html)>self::MAX_BYTES) return ['body'=>$body,'reason'=>'超过 256 KiB，本处仅审阅前段，请用旧后台编辑。'];
        if (self::inlineMarkers($html)) return ['body'=>$body,'reason'=>'正文含旧版嵌入标记，请在旧后台处理。'];
        if (!str_contains((string)preg_replace(self::BASIC,'',$html),'<')) {
            return ['body'=>$body,'format'=>'text'];
        }
        $parts=self::richParts($html);
        if ($parts===null) return ['body'=>$body,'reason'=>'含图片、链接或无法保留的复杂排版，可改标题与排序；正文请在旧后台处理。'];
        $segments=[];
        foreach ($parts as $index=>$part) {
            if ($index%2===0 && self::visible(self::decode($part))) $segments[]=['index'=>$index,'text'=>self::decode($part)];
        }
        return $segments ? ['body'=>$body,'format'=>'segments','segments'=>$segments]
            : ['body'=>$body,'reason'=>'没有可校对的文本片段。'];
    }

    public static function save(PDO $pdo,string $old,string $field,mixed $value): string
    {
        $view=self::view($old);
        if ($field==='body' && ($view['format'] ?? null)==='text') {
            $text=self::text($value);
            if ($text===$view['body']) return $old;
            $body='<p>'.implode('</p><p>',explode("\n",self::escape($text))).'</p>';
        } elseif ($field==='segments' && ($view['format'] ?? null)==='segments') {
            $known=array_column($view['segments'],'text','index');
            if (!is_array($value) || !$value || array_diff_key($value,$known)) throw new HttpException(422,'请核对需要修改的正文段落。');
            $parts=self::richParts($old);
            foreach ($value as $index=>$text) {
                $text=self::text($text,false);
                if ($text===$known[$index]) continue;
                $parts[$index]=str_replace("\n",'<br>',self::escape($text));
            }
            $body=implode('',$parts);
            if ($body===$old) return $old;
            $text=self::display($body);
        } else {
            throw new HttpException(422,'章节正文或排版不支持这种修改，请重新打开核对。');
        }
        if (!self::visible($text) || strlen($body)>self::MAX_BYTES || self::reference($body) || self::inlineMarkers($body)) {
            throw new HttpException(422,'正文不得为空、超过 256 KiB 或包含旧版嵌入或采集标记。');
        }
        if (in_array(strlen($body),self::CACHE_LENGTHS,true)) $body.="\n";
        Manuscripts::assertLegacyWords($pdo,$body,$text);
        return $body;
    }

    private static function reference(string $value): bool
    {
        $trim=trim($value);
        return str_contains($value,'{697}') || str_contains($value,'http')
            || preg_match('~\A(?:(?:[a-z][a-z0-9+.-]*:)?//|[0-9]{4}(?:/[0-9]{1,2}){1,3}/[a-f0-9]{32}\z)~i',$trim)===1
            || (!str_contains($value,'<') && in_array(strlen($value),self::CACHE_LENGTHS,true));
    }

    private static function display(string $html): string
    {
        // Remove source line breaks *between* block tags, not author-entered blank paragraphs.
        $html=preg_replace('~(</(?:p|div)>|<br\s*/?>)[ \t]*\n[ \t\n]*(?=</?(?:p|div)\b)~i','$1',str_replace(["\r\n","\r"],"\n",$html));
        $ending=preg_match('~</(?:p|div|blockquote|h[1-6])\s*>\s*\z~i',$html)===1;
        if ($ending) $html=rtrim($html," \t\n");
        $text=preg_replace('~</(?:p|div|blockquote|h[1-6])\s*>|<br\s*/?>~i',"\n",$html);
        $text=self::decode(strip_tags($text));
        return $ending ? substr($text,0,-1) : $text;
    }

    private static function inlineMarkers(string $html): bool
    {
        // The legacy reader strips inline HTML before substituting its own placeholders.
        return preg_match('~697img|\{/?a\}~',strip_tags($html))===1;
    }

    private static function decode(string $part): string
    {
        return str_replace(["\r\n","\r"],"\n",html_entity_decode($part,ENT_QUOTES|ENT_HTML5,'UTF-8'));
    }

    private static function visible(string $text): bool
    {
        return preg_match('/[^\s\p{Cf}\p{Default_Ignorable_Code_Point}]/u',$text)===1;
    }

    private static function text(mixed $value,bool $required=true): string
    {
        if (!is_string($value) || strlen($value)>self::MAX_BYTES || !mb_check_encoding($value,'UTF-8')
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f-\x9f\x{10000}-\x{10ffff}]/u',$value)
            || ($required && !self::visible($value))) {
            throw new HttpException(422,'请检查正文和长度；旧站作品表不支持表情等四字节字符。');
        }
        return str_replace(["\r\n","\r"],"\n",$value);
    }

    private static function escape(string $text): string
    {
        // Keep both the CMS and the old reader's text-to-tag substitutions out of new prose.
        return strtr(htmlspecialchars($text,ENT_QUOTES,'UTF-8'),[
            '{'=>'&#123;','}'=>'&#125;','['=>'&#91;',']'=>'&#93;','http'=>'&#104;ttp','697img'=>'&#54;97img',
        ]);
    }

    /** Preserve original safe tags/whitespace, not parser-repaired markup or arbitrary attributes. */
    private static function richParts(string $html): ?array
    {
        $parts=preg_split('~(<[^<>\r\n]{1,768}>)~',$html,-1,PREG_SPLIT_DELIM_CAPTURE);
        if ($parts===false || count($parts)>3001) return null;
        $stack=[];
        $tag=<<<'REGEX'
~\A<(/?)(p|div|br|span|b|strong|i|em|u|s|sub|sup|blockquote|h[1-6])(?:\s+style\s*=\s*(?:"([^"]*)"|'([^']*)'))?\s*(/?)>\z~i
REGEX;
        foreach ($parts as $i=>$part) {
            if ($i%2===0) {
                if (str_contains($part,'<')) return null;
                continue;
            }
            if (!preg_match($tag,$part,$m,PREG_UNMATCHED_AS_NULL)) return null;
            $name=strtolower($m[2]);
            $style=$m[3] ?? $m[4];
            if ($style!==null && ($m[1] || !in_array($name,['p','div','span'],true) || !self::safeStyle($style))) return null;
            if ($name==='br' && !$m[1]) continue;
            if ($m[5]) return null;
            if ($m[1]) {
                if (array_pop($stack)!==$name) return null;
            } else {
                $stack[]=$name;
                if (count($stack)>24) return null;
            }
        }
        return $stack ? null : $parts;
    }

    private static function safeStyle(string $style): bool
    {
        foreach (explode(';',$style) as $declaration) {
            if (trim($declaration)==='') continue;
            if (!preg_match('/\A\s*(text-align|text-indent|font-size|font-family|line-height|margin(?:-(?:top|right|bottom|left))?|color|background-color|font-weight|font-style|text-decoration)\s*:\s*(.*?)\s*\z/is',$declaration,$m)
                || !preg_match('/\A(?:[\p{L}\p{N}\s.,%#"\x27-]+|rgba?\([\d.,%\s]+\))\z/iu',$m[2])) return false;
        }
        return true;
    }
}
