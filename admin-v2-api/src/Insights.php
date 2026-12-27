<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use PDO;
use PDOException;

/** Hourly first-party observations and independent legacy facts. Never count an API hit as a read. */
final class Insights
{
    private array $warnings = [];
    private array $series = [];
    private string $begin;
    private string $end;
    private string $surfaceSql;
    private array $surfaceArgs;
    private string $format;
    private ?array $rollup = null;

    public function __construct(private PDO $db, private ?PDO $legacy, private Rbac $rbac)
    {
    }

    private function window(array $filters, int $now): int
    {
        $days = $filters['days'] ?? '7';
        $surface = $filters['surface'] ?? 'all';
        if (!in_array($days, ['1','7','30'], true) || !in_array($surface, ['all','pc','wap','app'], true)) {
            throw new HttpException(422, '请选择今日、近 7 日或近 30 日，以及可用的站点。');
        }
        $this->warnings = $this->series = [];
        $this->rollup = null;
        $local = $now + 28800;
        $midnight = $local - $local % 86400;
        $start = $midnight - ((int) $days - 1) * 86400;
        $this->begin = gmdate('Y-m-d H:i:s', $start);
        $this->end = gmdate('Y-m-d H:i:s', $local);
        $this->surfaceSql = $surface === 'all' ? "surface IN ('pc','wap','app')" : 'surface=?';
        $this->surfaceArgs = $surface === 'all' ? [] : [$surface];
        $this->format = $days === '1' ? '%H:00' : '%m-%d';
        for ($time = $start; $time <= $local; $time += $days === '1' ? 3600 : 86400) {
            $label = gmdate($days === '1' ? 'H:00' : 'm-d', $time);
            $this->series[$label] = ['label' => $label, 'published' => null, 'visits' => null,
                'active' => null, 'chapterOpens' => null, 'reads' => null, 'bookOpens' => null];
        }
        return $midnight;
    }

    /** CLI-only. No content names, session hashes, account IDs, roles or legacy facts are cached. */
    public function summarize(string $surface, string $days, int $now): void
    {
        if (PHP_SAPI!=='cli' || getenv('SH_PULSE_WARM')!=='1') throw new \LogicException('CLI only');
        $midnight = $this->window(['days'=>$days,'surface'=>$surface],$now);
        $summary = ['activity'=>null,'readerBoard'=>null];
        $this->activity($summary, $now, $midnight, true);
        $summary['trend'] = $this->series;
        $books = $this->bookTotals([]);
        $summary['books'] = count($books)>20000 ? null : $books;
        self::query($this->db,'INSERT INTO ay_v2_pulse_rollup(surface,span_days,observed_at,report) VALUES(?,?,?,?) AS incoming
            ON DUPLICATE KEY UPDATE report=IF(incoming.observed_at>=ay_v2_pulse_rollup.observed_at,incoming.report,ay_v2_pulse_rollup.report),
            observed_at=GREATEST(ay_v2_pulse_rollup.observed_at,incoming.observed_at)',[$surface,(int)$days,$now,json_encode($summary,JSON_THROW_ON_ERROR)]);
    }

    private function summary(array $filters, int $now): ?array
    {
        if (getenv('ADMIN_V2_PULSE_ROLLUP')!=='1') return null;
        try {
            // Don't carry yesterday's DAU across midnight. Never present a stale report as live.
            $lower = max($now-120, $now-($now+28800)%86400);
            $row = self::query($this->db,'SELECT observed_at,report FROM ay_v2_pulse_rollup
                WHERE surface=? AND span_days=? AND observed_at BETWEEN ? AND ?',
                [$filters['surface'] ?? 'all',$filters['days'] ?? '7',$lower,$now])->fetch();
            if (!$row) return null;
            $value = json_decode($row['report'],true,10,JSON_THROW_ON_ERROR);
            if (!is_array($value) || empty($value['coverage']['first']) || !isset($value['trend'],$value['activity'])) return null;
            return ['asOf'=>gmdate('Y-m-d H:i:s',$row['observed_at']+28800)] + $value;
        } catch (PDOException | \JsonException) {
            $this->warnings[]='预汇总暂不可用，已改为实时查询';
            return null;
        }
    }

    public function overview(array $user, array $filters, ?int $at = null): array
    {
        $this->rbac->requirePermission($user, 'dashboard.read');
        $now = $at ?? time();
        $midnight = $this->window($filters,$now);
        $data = ['at' => $this->end, 'begin' => $this->begin, 'pendingBooks' => null, 'pendingChapters' => null,
            'publications' => null, 'activity' => null, 'readerBoard' => null, 'rankings' => null, 'coverage' => null];
        $can = fn(string $code): bool => $this->rbac->allows((int) $user['id'], $code);
        if ($can('analytics.site.read') || ($can('books.read') && $can('analytics.books.read'))) {
            $this->rollup = $this->summary($filters,$now);
            if ($this->rollup) $data['summaryAt']=$this->rollup['asOf'];
        }
        if ($this->legacy && $can('club.read')) {
            $this->attempt('社区举报队列未接入', function () use (&$data) {
                $data['pendingReports'] = (int) $this->legacy->query("SELECT COUNT(*) FROM ay_club_report WHERE status='open'")->fetchColumn();
            });
        }
        if ($can('analytics.site.read')) {
            $this->attempt('活动统计未接入或暂时不可用', function () use (&$data, $now, $midnight, $can) {
                $this->activity($data, $now, $midnight, $can('analytics.readers.read'));
            });
        }
        if ($can('books.read') && $this->legacy) {
            $this->attempt('作品待办不可用', function () use ($user, &$data) {
                $args = [];
                $scope = BookAccess::where($this->rbac, $user, $args);
                $data['pendingBooks'] = (int) self::query($this->legacy,
                    "SELECT COUNT(*) FROM ay_content b WHERE b.status=2 AND $scope", $args)->fetchColumn();
            });
            if ($can('chapters.read')) {
                $this->attempt('章节待办不可用', function () use ($user, &$data) {
                    $args = [];
                    $scope = BookAccess::where($this->rbac, $user, $args, 'chapters.read');
                    $data['pendingChapters'] = (int) self::query($this->legacy,
                        "SELECT COUNT(*) FROM ay_article a JOIN ay_content b ON b.id=a.id WHERE a.status=2 AND $scope", $args)->fetchColumn();
                });
                $this->attempt('章节首发时间不可用，未以编辑时间替代', function () use ($user, &$data) {
                    $args = [$this->begin, $this->end];
                    $scope = BookAccess::where($this->rbac, $user, $args, 'chapters.read');
                    $result = self::query($this->legacy, "SELECT DATE_FORMAT(a.first_published_at,'{$this->format}') AS tick, COUNT(*) AS n
                        FROM ay_article a JOIN ay_content b ON b.id=a.id
                        WHERE a.first_published_at BETWEEN ? AND ? AND $scope GROUP BY tick", $args)->fetchAll(PDO::FETCH_KEY_PAIR);
                    foreach ($this->series as $label => &$item) {
                        $item['published'] = (int) ($result[$label] ?? 0);
                    }
                    unset($item);
                    $data['publications'] = array_sum($result);
                });
            }
            if ($can('analytics.books.read')) {
                $data['rankings'] = [];
                foreach (['favorites','orders'] as $source) {
                    $this->attempt($source === 'orders' ? '金币订单榜不可用' : '收藏榜不可用', function () use ($user, &$data, $source) {
                        $data['rankings'][$source] = $this->legacyRank($user, $source);
                    });
                }
                $this->attempt('作品阅读榜未接入或暂时不可用', function () use (&$data, $user) {
                    $data['rankings'] += $this->readingRanks($user);
                });
            }
        } elseif ($can('books.read')) {
            $this->warnings[] = '旧站只读库尚未连接';
        }
        return $data + ['trend' => array_values($this->series), 'warnings' => $this->warnings];
    }

    /** The old login field is a last-seen date, never a source for DAU. */
    public function legacyCounters(array $user, ?int $at=null): array
    {
        $this->rbac->requirePermission($user,'dashboard.read');
        $this->rbac->requirePermission($user,'analytics.legacy.read');
        $now=($at ?? time())+28800;
        $day=gmdate('Y-m-d',$now);
        $data=['date'=>$day,'members'=>null,'traffic'=>null];
        $this->warnings=[];
        $this->attempt('会员计数未接入',function () use (&$data,$day,$now) {
            $data['members']=array_map('intval',self::query($this->legacy,"SELECT COUNT(*) AS total,
              COUNT(IF(register_time BETWEEN ? AND ?,1,NULL)) AS today,
              COUNT(IF(register_time>=? AND register_time<?,1,NULL)) AS yesterday,
              COUNT(IF(last_login_time=?,1,NULL)) AS logged,
              COUNT(IF(last_login_time=? AND register_time BETWEEN ? AND ?,1,NULL)) AS newcomers
              FROM ay_member",[$day,gmdate('Y-m-d H:i:s',$now),gmdate('Y-m-d',$now-86400),$day,$day,$day,$day,gmdate('Y-m-d H:i:s',$now)])->fetch());
        });
        $this->attempt('旧版 PV 计数未接入',function () use (&$data) {
            $data['traffic']=$this->legacy->query('SELECT last_time,all_ip,all_pv,today_ip,today_pv,yesterday_ip,yesterday_pv
                FROM ay_tj WHERE id=1')->fetch() ?: null;
        });
        return $data+['warnings'=>$this->warnings];
    }

    /** Capability and actual book range are intersected even for a direct link from a ranking. */
    public function book(array $user, int $id, array $filters, ?int $at=null): array
    {
        $this->window($filters,$at ?? time());
        $args=[$id];
        $scope=BookAccess::where($this->rbac,$user,$args,'analytics.books.read');
        $book=self::query($this->legacy,"SELECT b.title,b.author FROM ay_content b WHERE b.id=? AND $scope",$args)->fetch();
        if (!$book) throw new HttpException(404,'作品不存在或数据不在授权范围内。');
        $data=['title'=>$book['title'],'author'=>$book['author'],'at'=>$this->end,'begin'=>$this->begin,
            'activity'=>null,'publications'=>null,'favorites'=>null,'orders'=>null];
        $this->attempt('该书阅读数据暂不可用',function () use (&$data,$id) {
            $rows=$this->bookTotals([$id]);
            if (!$rows) return;
            $parts=self::query($this->db,"SELECT DATE_FORMAT(bucket,'{$this->format}') AS tick,
                SUM(visits) AS visits, COUNT(DISTINCT subject_key) AS active, SUM(book_opens) AS bookOpens,
                SUM(chapter_opens) AS chapterOpens, SUM(effective_reads) AS `reads` FROM ay_v2_pulse_hours
                WHERE book_id=? AND bucket BETWEEN ? AND ? AND $this->surfaceSql GROUP BY tick",
                [$id,$this->begin,$this->end,...$this->surfaceArgs]);
            $reads=0;
            foreach ($parts as $row) {
                foreach (['visits','active','bookOpens','chapterOpens','reads'] as $key) $this->series[$row['tick']][$key]=(int)$row[$key];
                $reads+=(int)$row['reads'];
            }
            $data['activity']=['reads'=>$reads]+array_map('intval',array_intersect_key($rows[0],array_flip(['readers','opens','chapters','duration'])));
        });
        if ($this->rbac->allows((int)$user['id'],'chapters.read')) {
            $this->attempt('该书首发计数暂不可用', function () use (&$data,$user,$id) {
                $args=[$id];
                $scope=BookAccess::where($this->rbac,$user,$args,'analytics.books.read','chapters.read');
                if (!self::query($this->legacy,"SELECT 1 FROM ay_content b WHERE b.id=? AND $scope",$args)->fetchColumn()) return;
                $published=self::query($this->legacy,"SELECT DATE_FORMAT(first_published_at,'{$this->format}') AS tick,COUNT(*) AS n
                    FROM ay_article WHERE id=? AND first_published_at BETWEEN ? AND ? GROUP BY tick",
                    [$id,$this->begin,$this->end])->fetchAll(PDO::FETCH_KEY_PAIR);
                $data['publications']=array_sum($published);
                foreach ($this->series as $label=>&$item) $item['published']=(int)($published[$label] ?? 0);
                unset($item);
            });
        }
        foreach (['favorites'=>['ay_member_stow','COUNT(DISTINCT uid)',''],'orders'=>['ay_member_buy','COUNT(*)'," AND lx='1'"]] as $key=>[$table,$expr,$filter]) {
            $this->attempt(($key==='orders'?'金币订阅':'收藏').'暂不可用',function () use (&$data,$key,$table,$expr,$filter,$id) {
                $data[$key]=(int)self::query($this->legacy,"SELECT $expr FROM $table WHERE id=? AND create_time BETWEEN ? AND ?$filter",
                    [$id,$this->begin,$this->end])->fetchColumn();
            });
        }
        return $data+['trend'=>array_values($this->series),'warnings'=>$this->warnings];
    }

    private function activity(array &$data, int $now, int $midnight, bool $canList): void
    {
        if ($this->rollup) {
            // Use the short indexed time window for live presence, never the cached value.
            $live=self::query($this->db,"SELECT member_hint<>'' AS logged,COUNT(DISTINCT subject_key) AS n,MAX(last_seen) AS latest
                FROM ay_v2_pulse_hours WHERE last_seen BETWEEN ? AND ? AND $this->surfaceSql GROUP BY logged",
                [$now-300,$now,...$this->surfaceArgs])->fetchAll();
            $online=array_column($live,'n','logged');
            $data['activity']=$this->rollup['activity'];
            $data['coverage']=$this->rollup['coverage'];
            $data['coverage']['stale']=!$live;
            if ($live) $data['coverage']['latest']=gmdate('Y-m-d H:i:s',max(array_column($live,'latest'))+28800);
            foreach (['guests','members'] as $i=>$group) {
                $data['activity'][$group]['online']=(int)($online[$i] ?? 0);
                if (!$canList) $data['activity'][$group]['longest']=null;
            }
            if ($canList) $data['readerBoard']=$this->rollup['readerBoard'];
            foreach ($this->rollup['trend'] as $label=>$item) {
                if (!isset($this->series[$label])) continue;
                foreach (['visits','active','bookOpens','chapterOpens','reads'] as $key) $this->series[$label][$key]=$item[$key];
            }
            return;
        }
        $from = gmdate('Y-m-d', $midnight - 29 * 86400);
        $where = "bucket BETWEEN ? AND ? AND $this->surfaceSql";
        $args = [$from, $this->end, ...$this->surfaceArgs];
        $rows = self::query($this->db, "SELECT member_hint<>'' AS logged, MIN(bucket) AS first_seen, MAX(last_seen) AS latest,
              COUNT(DISTINCT IF(last_seen>=?,subject_key,NULL)) AS online,
              COUNT(DISTINCT IF(bucket>=?,subject_key,NULL)) AS daily,
              COUNT(DISTINCT IF(bucket>=?,subject_key,NULL)) AS weekly, COUNT(DISTINCT subject_key) AS monthly
            FROM ay_v2_pulse_hours WHERE $where GROUP BY logged",
            [$now - 300, gmdate('Y-m-d', $midnight), gmdate('Y-m-d', $midnight - 6 * 86400), ...$args])->fetchAll();
        if (!$rows) {
            $data['coverage'] = ['first' => null, 'latest' => null, 'stale' => true];
            return;
        }
        $first = min(array_column($rows, 'first_seen'));
        $latest = (int) max(array_column($rows, 'latest'));
        $data['coverage'] = ['first' => $first, 'latest' => gmdate('Y-m-d H:i:s', $latest + 28800), 'stale' => $latest < $now - 300];
        $blank = ['online' => 0,'daily' => 0,'weekly' => 0,'monthly' => 0,'readers' => 0,'average' => null,'longest' => null];
        $groups = ['members' => $blank, 'guests' => $blank];
        foreach ($rows as $row) {
            foreach (['online','daily','weekly','monthly'] as $key) {
                $groups[$row['logged'] ? 'members' : 'guests'][$key] = (int) $row[$key];
            }
        }
        $args[0] = $this->begin;
        $totals = "SELECT subject_key, MAX(member_hint) AS hint, SUM(seconds_read) AS duration
            FROM ay_v2_pulse_hours WHERE $where GROUP BY subject_key HAVING MAX(engaged)=1";
        // Calculate averages and top rows from the same pass over per-reader totals.
        $stats = self::query($this->db,"SELECT * FROM (SELECT hint<>'' AS logged,hint,CAST(duration AS UNSIGNED) AS seconds,
            COUNT(*) OVER (PARTITION BY hint<>'') AS readers,ROUND(AVG(duration) OVER (PARTITION BY hint<>'')) AS average,
            ROW_NUMBER() OVER (PARTITION BY hint<>'' ORDER BY duration DESC,subject_key) AS place
            FROM ($totals) t) ranked WHERE place<=5 ORDER BY logged,place", $args);
        $board = ['members'=>[],'guests'=>[]];
        foreach ($stats as $row) {
            $key = $row['logged'] ? 'members' : 'guests';
            $groups[$key]['readers'] = (int) $row['readers'];
            $groups[$key]['average'] = (int) $row['average'];
            if ($canList && $groups[$key]['readers'] >= 5) {
                $groups[$key]['longest'] ??= (int)$row['seconds'];
                $board[$key][]=['hint'=>$row['hint'],'seconds'=>(int)$row['seconds']];
            }
        }
        $buckets = self::query($this->db, "SELECT DATE_FORMAT(bucket,'{$this->format}') AS tick,
            SUM(visits) AS visits, COUNT(DISTINCT subject_key) AS active, SUM(book_opens) AS bookOpens,
            SUM(chapter_opens) AS chapterOpens, SUM(effective_reads) AS `reads` FROM ay_v2_pulse_hours WHERE $where GROUP BY tick", $args);
        foreach ($buckets as $row) {
            foreach (['visits','active','bookOpens','chapterOpens','reads'] as $key) {
                $this->series[$row['tick']][$key] = (int) $row[$key];
            }
        }
        $data['activity'] = $groups;
        if ($canList) $data['readerBoard']=$board;
    }

    private function legacyRank(array $user, string $source): array
    {
        [$table, $value, $filter] = $source === 'orders' ? ['ay_member_buy','COUNT(*)',"AND s.lx='1'"]
            : ['ay_member_stow','COUNT(DISTINCT s.uid)',''];
        $args = [$this->begin, $this->end];
        $scope = BookAccess::where($this->rbac, $user, $args, 'analytics.books.read');
        return self::query($this->legacy, "SELECT CAST(b.id AS CHAR) AS id,b.title,$value AS value FROM $table s
            JOIN ay_content b ON b.id=s.id WHERE s.create_time BETWEEN ? AND ? $filter AND $scope
            GROUP BY b.id,b.title HAVING value>0 ORDER BY value DESC,b.id DESC LIMIT 10", $args)->fetchAll();
    }

    private function bookTotals(array $ids): array
    {
        $filter = $ids ? 'book_id IN ('.implode(',',array_fill(0,count($ids),'?')).')' : 'book_id>0';
        return self::query($this->db, "SELECT book_id AS id,SUM(book_opens) AS opens,SUM(chapter_opens) AS chapters,
            COUNT(DISTINCT IF(engaged=1,subject_key,NULL)) AS readers,SUM(seconds_read) AS duration
            FROM ay_v2_pulse_hours WHERE bucket BETWEEN ? AND ? AND $this->surfaceSql AND $filter
            GROUP BY book_id LIMIT 20001", [$this->begin, $this->end, ...$this->surfaceArgs, ...$ids])->fetchAll();
    }

    private function readingRanks(array $user): array
    {
        $args = [];
        $scope = BookAccess::where($this->rbac, $user, $args, 'analytics.books.read');
        $titles = self::query($this->legacy, "SELECT b.id,b.title FROM ay_content b WHERE $scope ORDER BY b.id LIMIT 20001", $args)
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        if (count($titles) > 20000) {
            $this->warnings[] = '作品量超过本版聚合上限，阅读榜暂停';
            return [];
        }
        if (!$titles) {
            return [];
        }
        $rows = isset($this->rollup['books']) ? array_values(array_filter($this->rollup['books'],
            static fn(array $item): bool=>isset($titles[$item['id']]))) : $this->bookTotals(array_keys($titles));
        $boards = [];
        if ($rows) {
            foreach (['readers','opens','duration','chapters'] as $key) {
                usort($rows, static fn($a, $b) => $b[$key] <=> $a[$key] ?: $b['duration'] <=> $a['duration'] ?: $b['id'] <=> $a['id']);
                $boards[$key] = [];
                foreach (array_slice($rows, 0, 10) as $row) {
                    if ($row[$key] > 0) {
                        $boards[$key][] = ['id' => (string) $row['id'], 'title' => $titles[$row['id']], 'value' => (int) $row[$key]];
                    }
                }
            }
        }
        return $boards;
    }

    private function attempt(string $label, callable $query): void
    {
        try {
            $query();
        } catch (PDOException $e) {
            $this->warnings[] = $label;
            error_log('admin-v2 insights: ' . $label . ' / ' . $e->getCode());
        }
    }

    private static function query(PDO $db, string $sql, array $args): \PDOStatement
    {
        $statement = $db->prepare($sql);
        $statement->execute($args);
        return $statement;
    }
}
