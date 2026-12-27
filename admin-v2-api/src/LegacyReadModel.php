<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Read-only adapter for the legacy Shan tables; it never bypasses legacy write rules. */
final class LegacyReadModel
{
    private array $columnCache = [];

    public function __construct(private ?PDO $db, private Rbac $rbac)
    {
    }

    public static function publicName(?string $name): string
    {
        return preg_match('/@|(?<![0-9])1[3-9][0-9]{9}(?![0-9])/', (string)$name) ? '（联系方式已隐藏）' : (string)$name;
    }

    // 仅返回站内公开图片。旧缩略图文件名含额外的 32 位标记，不能用会回写默认图的 ico()。
    public static function avatarPath(?string $value): string
    {
        return self::imagePath($value, 'uploads/(?:empty|thumb/headpic|media/avatars/[0-9]{4}/[0-9]{2}/[a-f0-9]{2})/'
            . '|static/upload/image/[0-9]{8}/');
    }

    public static function coverPath(?string $value): string
    {
        return self::imagePath($value, 'uploads/(?:thumb/[0-9]+|author/[0-9]{4}/[0-9]{2}|empty)/'
            . '|static/upload/(?:[a-z0-9_-]+/)*');
    }

    private static function imagePath(?string $value, string $folders): string
    {
        $pattern = '~\A/?((?:' . $folders . ')[a-z0-9_-]+(?:\.[a-f0-9]{32})?\.(?:jpe?g|png|gif|webp))\z~i';
        return preg_match($pattern, (string)$value, $match) ? '/' . $match[1] : '';
    }

    public function authors(array $user, int $current, int $size, string $keyword, array $filters = []): array
    {
        $columns = $this->columns('ay_member');
        // Without the discriminator this would return ordinary members as authors.
        if (array_diff(['id', 'ucode', 'sign'], $columns)) {
            return ['records' => [], 'current' => $current, 'size' => $size, 'total' => 0, 'connected' => false];
        }
        $select = array_values(array_intersect(['id', 'ucode', 'username', 'nickname', 'status', 'sign'], $columns));
        $ids = $this->rbac->resourceValues($user, 'authors');
        $where = ['sign <> 0'];
        $params = [];
        foreach (['sign'=>['1','2','3','4'],'status'=>['0','1']] as $key=>$options) {
            $value=$filters[$key] ?? '';
            if ($value==='') continue;
            if (!in_array($value,$options,true) || !in_array($key,$columns,true)) throw new HttpException(422,'请核对作者筛选条件。');
            $where[]="$key=:$key";
            $params[$key]=$value;
        }
        if (BookAccess::constrainAuthor($user)) {
            $where[] = 'EXISTS(SELECT 1 FROM ay_content b WHERE b.mcode=18 AND b.uid=ay_member.ucode AND ' . BookAccess::editor($user, 'b.') . ')';
        }
        if ($ids !== null) {
            if (!$ids) {
                return ['records' => [], 'current' => $current, 'size' => $size, 'total' => 0, 'connected' => true];
            }
            $where[] = self::inCondition('ucode', $ids, $params);
        }
        $page = $this->page('ay_member', $select, ['username', 'nickname', 'ucode'], $where, $params, $current, $size, $keyword);
        foreach ($page['records'] as &$row) {
            foreach (['username','nickname'] as $field) {
                if (isset($row[$field])) $row[$field] = self::publicName($row[$field]);
            }
            $row['id'] = (string) $row['id'];
            if (isset($row['ucode'])) {
                $row['ucode'] = (string) $row['ucode'];
            }
        }
        unset($row);
        return $page;
    }

    public function books(array $user, int $current, int $size, string $keyword, array $filters = []): array
    {
        $columns = $this->columns('ay_content');
        // Legacy CMS pages share the same table; missing column grants must not
        // be interpreted as a site where every record is a novel.
        if (!in_array('mcode', $columns, true)) {
            return ['records' => [], 'current' => $current, 'size' => $size, 'total' => 0, 'connected' => false];
        }
        $select = array_values(array_intersect(['id', 'title', 'author', 'status', 'uid', 'ucode', 'scode', 'sorting', 'update_time', 'ico'], $columns));
        if (!in_array('id', $select, true)) {
            return ['records' => [], 'current' => $current, 'size' => $size, 'total' => 0, 'connected' => false];
        }
        $scope = $this->rbac->resourceScope($user, 'books');
        $where = $params = [];
        if (isset($user['_legacy'])) {
            $where[] = BookAccess::editor($user);
        }
        $where[] = 'mcode=18';
        $topic=$filters['topic'] ?? '';
        if ($topic!=='') {
            if (!is_string($topic) || !preg_match('/^[1-9][0-9]{0,9}$/D',$topic) || !in_array('zt',$columns,true)) {
                throw new HttpException(422,'请输入有效的专题编号。');
            }
            $where[]='FIND_IN_SET(:topic,zt)>0';
            $params['topic']=$topic;
        }
        foreach (['category'=>'scode','editor'=>'ucode','app'=>'app_channel'] as $key=>$column) {
            $value=$filters[$key] ?? '';
            if ($value==='') continue;
            if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D',$value) || !in_array($column,$columns,true)
                || ($key==='app' && !in_array($value,['0','1','2'],true))) throw new HttpException(422,'请核对栏目、责编或频道条件。');
            $where[]="$column = :$key";
            $params[$key]=$value;
        }
        if (($filters['ownership'] ?? '')!=='') {
            $where[]=match($filters['ownership']) {
                'author'=>'uid>0', 'desk'=>'uid=0', default=>throw new HttpException(422,'归属条件无效。')
            };
        }
        $zone = $filters['zone'] ?? '';
        $zones = ['top' => 'istop', 'recommend' => 'isrecommend', 'headline' => 'isheadline',
            'choice' => 'bjlj', 'hot' => 'rdjx', 'series' => 'hrlz', 'potential' => 'qljz'];
        if ($zone !== '') {
            if (!is_string($zone) || !isset($zones[$zone]) || !in_array($zones[$zone], $columns, true)) {
                throw new HttpException(422, '当前数据源不支持该推荐专区。');
            }
            $where[] = $zones[$zone] . ' = 1';
        }
        $owner = $filters['owner'] ?? '';
        if ($owner !== '') {
            if (!is_string($owner) || !preg_match('/^[1-9][0-9]{0,18}$/D', $owner) || !in_array('uid', $columns, true)) {
                throw new HttpException(422, '请输入正确的作者编号。');
            }
            $where[] = 'uid = :owner';
            $params['owner'] = $owner;
        }
        $status = $filters['status'] ?? '';
        if ($status !== '') {
            if (!in_array($status, ['0', '1', '2'], true) || !in_array('status', $columns, true)) {
                throw new HttpException(422, '作品状态无效。');
            }
            $where[] = 'status = :status';
            $params['status'] = $status;
        }
        if ($scope !== null) {
            $allowed = [];
            if ($scope['ids']) {
                $allowed[] = self::inCondition('id', array_map('intval', $scope['ids']), $params);
            }
            if ($scope['bookOwners'] && in_array('uid', $columns, true)) {
                $allowed[] = self::inCondition('uid', $scope['bookOwners'], $params);
            }
            if (!$allowed) {
                return ['records' => [], 'current' => $current, 'size' => $size, 'total' => 0, 'connected' => true];
            }
            $where[] = '(' . implode(' OR ', $allowed) . ')';
        }
        $order = $filters['order'] ?? '';
        if ($order!=='' && (!in_array($order,['sorting','update_time'],true) || !in_array($order,$columns,true))) {
            throw new HttpException(422,'当前数据源不支持该排序。');
        }
        $page = $this->page('ay_content', $select, ['title', 'author', 'id'], $where, $params, $current, $size, $keyword,$order);
        foreach ($page['records'] as &$row) {
            // Preserve the exact route identifier even above JavaScript's safe integer range.
            $row['id'] = (string) $row['id'];
            $row['cover'] = self::coverPath($row['ico'] ?? null);
            unset($row['ico']);
        }
        unset($row);
        return $page;
    }

    /**
     * Read chapter titles and statuses only after confirming the parent book is in the user's book scope.
     * The route must additionally require books.read and chapters.read.
     */
    public function chapters(array $user, string $bookId, int $current, int $size, string $keyword, mixed $status = ''): array
    {
        if (!in_array($status, ['', '0', '1', '2', '3', '4'], true)) {
            throw new HttpException(422, '章节状态无效。');
        }
        $notFound = '作品不存在或无权查看。';
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/D', $bookId)) {
            throw new HttpException(404, $notFound);
        }

        $current = min(1_000_000, max(1, $current));
        $size = min(100, max(1, $size));
        $unavailable = [
            'connected' => false,
            'records' => [],
            'current' => $current,
            'size' => $size,
            'total' => 0,
        ];
        if (!$this->db) {
            return $unavailable;
        }

        $bookColumns = $this->columns('ay_content');
        $chapterColumns = $this->columns('ay_article');
        if (array_diff(['id', 'mcode'], $bookColumns)
            || !$chapterColumns
            || array_diff(['id', 'xid', 'xtitle', 'status'], $chapterColumns)) {
            return $unavailable;
        }

        $scope = $this->rbac->resourceScope($user, 'books');
        $scopeSql = '';
        $params = ['book_id' => $bookId];
        if ($scope !== null) {
            $allowed = [];
            if (!empty($scope['ids'])) {
                $allowed[] = self::inCondition('id', $scope['ids'], $params);
            }
            if (!empty($scope['bookOwners'])) {
                if (!in_array('uid', $bookColumns, true)) {
                    return $unavailable;
                }
                $allowed[] = self::inCondition('uid', $scope['bookOwners'], $params);
            }
            if (!$allowed) {
                throw new HttpException(404, $notFound);
            }
            $scopeSql = ' AND (' . implode(' OR ', $allowed) . ')';
        }
        $chapterScope = $this->rbac->resourceScope($user, 'books', 'chapters.read');
        if ($chapterScope !== null && !in_array($bookId, $chapterScope['ids'], true)) {
            if (!$chapterScope['bookOwners'] || !in_array('uid', $bookColumns, true)) {
                throw new HttpException(404, $notFound);
            }
            $holders = [];
            foreach ($chapterScope['bookOwners'] as $i => $owner) {
                $params['chapter_owner_' . $i] = $owner;
                $holders[] = ':chapter_owner_' . $i;
            }
            $scopeSql .= ' AND uid IN (' . implode(',', $holders) . ')';
        }
        if (isset($user['_legacy'])) {
            $scopeSql .= ' AND ' . BookAccess::editor($user);
        }
        $scopeSql .= ' AND mcode=18';

        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->db->beginTransaction();
        }
        try {
            $bookQuery = $this->db->prepare(
                'SELECT id FROM ay_content WHERE id = :book_id' . $scopeSql . ' LIMIT 1'
            );
            $bookQuery->execute($params);
            $bookRow = $bookQuery->fetch();
            if (!is_array($bookRow)) {
                throw new HttpException(404, $notFound);
            }

            $where = 'id = :chapter_book_id AND EXISTS (SELECT 1 FROM ay_content WHERE id = :book_id' . $scopeSql . ')';
            $chapterParams = ['chapter_book_id' => $bookId] + $params;
            if ($status !== '') {
                $where .= ' AND status = :chapter_status';
                $chapterParams['chapter_status'] = $status;
            }
            if ($keyword !== '') {
                $where .= " AND xtitle LIKE :search_title ESCAPE '!'";
                $chapterParams['search_title'] = self::prefixPattern($keyword);
            }
            $count = $this->db->prepare('SELECT COUNT(*) FROM ay_article WHERE ' . $where);
            $query = $this->db->prepare(
                'SELECT xid AS id, xtitle AS title, status FROM ay_article WHERE ' . $where
                . ' ORDER BY xid DESC LIMIT :limit OFFSET :offset'
            );
            foreach ($chapterParams as $key => $value) {
                $count->bindValue(':' . $key, $value, PDO::PARAM_STR);
                $query->bindValue(':' . $key, $value, PDO::PARAM_STR);
            }
            $offset = ($current - 1) * $size;
            $count->execute();
            $total = (int) $count->fetchColumn();
            $query->bindValue(':limit', $size, PDO::PARAM_INT);
            $query->bindValue(':offset', $offset, PDO::PARAM_INT);
            $query->execute();
            $records = [];
            foreach ($query->fetchAll() as $row) {
                $records[] = [
                    'id' => (string) $row['id'],
                    'title' => (string) $row['title'],
                    'status' => $row['status'],
                ];
            }
            if ($ownsTransaction) {
                $this->db->commit();
            }
        } catch (\Throwable $error) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }

        return [
            'connected' => true,
            'records' => $records,
            'current' => $current,
            'size' => $size,
            'total' => $total,
            'book' => ['id' => $bookId],
        ];
    }

    public function chapterReviewPreview(array $user, string $bookId, string $chapterId, ?DateTimeImmutable $time = null): array
    {
        $notFound = '章节不存在或无权查看。';
        $unavailable = '旧站只读库的表、字段或索引不符合章节审核预览要求。';
        foreach ([$bookId, $chapterId] as $id) {
            if (!preg_match('/\A[1-9][0-9]{0,19}\z/D', $id) || (strlen($id) === 20 && strcmp($id, '18446744073709551615') > 0)) {
                throw new HttpException(404, $notFound);
            }
        }
        // The legacy moderation path casts xid to a PHP integer before selecting the chapter.
        $legacyMaxId = (string) PHP_INT_MAX;
        if (strlen($chapterId) > strlen($legacyMaxId)
            || (strlen($chapterId) === strlen($legacyMaxId) && strcmp($chapterId, $legacyMaxId) > 0)) {
            throw new HttpException(422, '章节编号超出旧后台可审核的范围。');
        }

        $bookTypes = $this->columnTypes('ay_content');
        $chapterTypes = $this->columnTypes('ay_article');
        $queueTypes = $this->columnTypes('ay_member_add_update');
        // Do not let MySQL's implicit numeric conversion match a malformed text identifier.
        if (!self::integerColumns($bookTypes, 'id', 'mcode') || !self::integerColumns($chapterTypes, 'id', 'xid', 'status')
            || !self::integerColumns($queueTypes, 'xid') || ($queueTypes['update_time'] ?? null) !== 'datetime'
            || !$this->hasLookupIndex('ay_content', 'id', unique: true)
            || !$this->hasLookupIndex('ay_article', 'xid', unique: true)
            || !$this->hasLookupIndex('ay_member_add_update', 'xid')) {
            throw new HttpException(503, $unavailable);
        }

        $params = ['book_id' => $bookId, 'chapter_id' => $chapterId];
        $where = ['b.id = CAST(:book_id AS UNSIGNED)', 'a.xid = CAST(:chapter_id AS UNSIGNED)'];
        $where[] = 'b.mcode=18';
        if (isset($user['_legacy'])) {
            $where[] = BookAccess::editor($user, 'b.');
        }
        $owners = null;
        foreach (['books.read', 'chapters.read', 'chapters.review.read'] as $permission) {
            $scope = $this->rbac->resourceScope($user, 'books', $permission);
            if ($scope === null || in_array($bookId, $scope['ids'], true)) {
                continue;
            }
            $owners = $owners === null ? $scope['bookOwners'] : array_intersect($owners, $scope['bookOwners']);
            if (!$owners) {
                throw new HttpException(404, $notFound);
            }
        }
        if ($owners !== null) {
            if (!self::integerColumns($bookTypes, 'uid')) {
                throw new HttpException(503, $unavailable);
            }
            $holders = [];
            foreach ($owners as $i => $owner) {
                $key = 'review_owner_' . $i;
                $params[$key] = $owner;
                $holders[] = 'CAST(:' . $key . ' AS UNSIGNED)';
            }
            $where[] = 'b.uid IN (' . implode(',', $holders) . ')';
        }

        // The old application compares legacy DATETIME values to Shanghai wall time at second precision.
        $zone = new DateTimeZone('Asia/Shanghai');
        $now = $time === null ? new DateTimeImmutable('now', $zone) : $time->setTimezone($zone);
        $params['evaluated_at'] = $now->format('Y-m-d H:i:s');
        require_once dirname(__DIR__, 2) . '/include/chapter-publish.fun.php';
        $decision = \sh_chapter_approval_sql('a', 'a.xid', ':evaluated_at');
        $hasAppointment = \sh_chapter_has_appointment_sql('a');
        // One SELECT keeps the parent scope, chapter state, and appointment observations together.
        $query = $this->db->prepare(
            'SELECT a.status, ' . $hasAppointment . ' AS has_appointment,
                CASE WHEN ' . $decision['eligible'] . ' THEN ' . $decision['nextStatus'] . ' END AS expected_status,
                (SELECT MAX(q.update_time) FROM ay_member_add_update q WHERE q.xid = a.xid) AS latest_appointment
             FROM ay_article a JOIN ay_content b ON b.id = a.id
             WHERE ' . implode(' AND ', $where) . ' LIMIT 2'
        );
        $query->execute($params);
        $rows = $query->fetchAll();
        if (!$rows) {
            throw new HttpException(404, $notFound);
        }
        if (count($rows) !== 1) {
            throw new HttpException(503, $unavailable);
        }
        $row = $rows[0];
        $rawStatus = (string) $row['status'];
        $status = in_array($rawStatus, ['0', '1', '2', '3', '4'], true) ? (int) $rawStatus : null;
        $expected = $status === null || $row['expected_status'] === null ? null : (int) $row['expected_status'];
        $latest = $expected === null || $row['latest_appointment'] === null
            ? null : str_replace(' ', 'T', (string) $row['latest_appointment']) . '+08:00';
        return [
            'bookId' => $bookId,
            'chapterId' => $chapterId,
            'status' => $status,
            'expectedStatus' => $expected,
            'hasAppointment' => (bool) $row['has_appointment'],
            'latestAppointmentAt' => $latest,
            'evaluatedAt' => $now->format(DATE_ATOM),
        ];
    }

    private function page(string $table, array $select, array $searchColumns, array $where, array $params, int $current, int $size, string $keyword,string $order=''): array
    {
        $searchColumns = array_values(array_intersect($searchColumns, $select));
        if ($keyword !== '' && $searchColumns) {
            $parts = [];
            foreach ($searchColumns as $index => $column) {
                $key = 'search_' . $index;
                $parts[] = $column . " LIKE :{$key} ESCAPE '!'";
                $params[$key] = self::prefixPattern($keyword);
            }
            $where[] = '(' . implode(' OR ', $parts) . ')';
        }
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $count = $this->db->prepare('SELECT COUNT(*) FROM ' . $table . $whereSql);
        $offset = ($current - 1) * $size;
        $sort = match($order) {'sorting'=>'sorting ASC, ', 'update_time'=>'update_time DESC, ', default=>''};
        $sql = 'SELECT ' . implode(', ', $select) . ' FROM ' . $table . $whereSql . ' ORDER BY ' . $sort . 'id DESC LIMIT :limit OFFSET :offset';
        $query = $this->db->prepare($sql);
        foreach ($params as $key => $value) {
            $type = is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
            $count->bindValue(':' . $key, $value, $type);
            $query->bindValue(':' . $key, $value, $type);
        }
        $count->execute();
        $total = (int) $count->fetchColumn();
        $query->bindValue(':limit', $size, PDO::PARAM_INT);
        $query->bindValue(':offset', $offset, PDO::PARAM_INT);
        $query->execute();
        return ['records' => $query->fetchAll(), 'current' => $current, 'size' => $size, 'total' => $total, 'connected' => true];
    }

    private static function inCondition(string $column, array $values, array &$params): string
    {
        $holders = [];
        foreach ($values as $index => $value) {
            $key = 'scope_' . $column . '_' . $index;
            $holders[] = ':' . $key;
            $params[$key] = $value;
        }
        return $column . ' IN (' . implode(',', $holders) . ')';
    }

    private static function prefixPattern(string $value): string
    {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    private function columns(string $table): array
    {
        return array_keys($this->columnTypes($table));
    }

    private function columnTypes(string $table): array
    {
        if (!$this->db || !in_array($table, ['ay_member', 'ay_content', 'ay_article', 'ay_member_add_update'], true)) {
            return [];
        }
        if (isset($this->columnCache[$table])) {
            return $this->columnCache[$table];
        }
        $statement = $this->db->prepare(
            'SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table'
        );
        $statement->execute(['table' => $table]);
        return $this->columnCache[$table] = array_column($statement->fetchAll(), 'DATA_TYPE', 'COLUMN_NAME');
    }

    private function hasLookupIndex(string $table, string $column, bool $unique = false): bool
    {
        $statement = $this->db->prepare(
            'SELECT * FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table
             ORDER BY INDEX_NAME, SEQ_IN_INDEX'
        );
        $statement->execute(['table' => $table]);
        $indexes = [];
        foreach ($statement->fetchAll() as $part) {
            $indexes[$part['INDEX_NAME']][] = $part;
        }
        foreach ($indexes as $parts) {
            $first = $parts[0];
            // Metadata fields differ across MySQL/MariaDB versions; older indexes are always visible.
            if (($first['IS_VISIBLE'] ?? 'YES') !== 'YES' || ($first['IGNORED'] ?? 'NO') !== 'NO'
                || !in_array($first['INDEX_TYPE'], ['BTREE', 'HASH'], true)) {
                continue;
            }
            if ($first['COLUMN_NAME'] === $column && (int) $first['SEQ_IN_INDEX'] === 1 && $first['SUB_PART'] === null
                && (!$unique || (count($parts) === 1 && (int) $first['NON_UNIQUE'] === 0))) {
                return true;
            }
        }
        return false;
    }

    private static function integerColumns(array $types, string ...$columns): bool
    {
        foreach ($columns as $column) {
            if (!in_array($types[$column] ?? '', ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true)) {
                return false;
            }
        }
        return true;
    }
}
