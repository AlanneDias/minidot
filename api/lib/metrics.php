<?php
declare(strict_types=1);

/*
 * Porte de public.site_metrics() e public.admin_overview().
 *
 * O original agregava em PL/pgSQL. Equivalencias usadas aqui:
 *   count(*) filter (where c)         -> SUM(c)                              (booleano = 1/0)
 *   count(distinct x) filter (where c)-> COUNT(DISTINCT CASE WHEN c THEN x END)
 *   generate_series(from, to)         -> preenchimento dos dias em PHP
 *   at time zone 'America/Sao_Paulo'  -> CONVERT_TZ(..., '+00:00', '-03:00')
 *
 * O offset fixo -03:00 e correto porque as tabelas de fuso do MySQL nao estao
 * carregadas e o Brasil nao adota horario de verao desde 2019. Se isso mudar,
 * carregue as tabelas (mysql_tzinfo_to_sql) e troque para 'America/Sao_Paulo'.
 */

const TZ_OFFSET = '-03:00';
const TZ_NAME   = 'America/Sao_Paulo';

/** Converte o periodo (datas em Sao Paulo) para limites UTC [start, end). */
function period_bounds(string $from, string $to): array
{
    $tz = new DateTimeZone(TZ_NAME);
    $d1 = DateTimeImmutable::createFromFormat('!Y-m-d', $from, $tz);
    $d2 = DateTimeImmutable::createFromFormat('!Y-m-d', $to, $tz);
    if (!$d1 || !$d2) {
        fail(400, 'invalid_period', 'datas devem estar no formato YYYY-MM-DD');
    }

    $days = (int) $d1->diff($d2)->format('%r%a') + 1;
    if ($days < 1 || $days > 366) {
        fail(400, 'invalid_period', 'periodo invalido: maximo 366 dias, e "to" nao pode ser anterior a "from"');
    }

    $utc = new DateTimeZone('UTC');
    return [
        'days'   => $days,
        'start'  => $d1->setTimezone($utc)->format('Y-m-d H:i:s'),
        'end'    => $d2->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'),
        'pstart' => $d1->modify('-' . $days . ' day')->setTimezone($utc)->format('Y-m-d H:i:s'),
        'from'   => $d1->format('Y-m-d'),
        'to'     => $d2->format('Y-m-d'),
        'd1'     => $d1,
    ];
}

/** Totais de um intervalo [start, end). */
function totals_for(string $siteId, string $start, string $end): array
{
    $sql = 'SELECT SUM(type = ?)                                             AS pageviews,
                   COUNT(DISTINCT CASE WHEN type = ? THEN visitor END)       AS visitors,
                   SUM(type = ?)                                             AS clicks,
                   COUNT(DISTINCT CASE WHEN type = ? THEN visitor END)       AS clickers
              FROM site_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ?';

    $st = db()->prepare($sql);
    $st->execute(['pageview', 'pageview', 'click', 'click', $siteId, $start, $end]);
    $r = $st->fetch() ?: [];

    return [
        'pageviews' => (int) ($r['pageviews'] ?? 0),
        'visitors'  => (int) ($r['visitors']  ?? 0),
        'clicks'    => (int) ($r['clicks']    ?? 0),
        'clickers'  => (int) ($r['clickers']  ?? 0),
    ];
}

/**
 * Agrupamento por uma coluna (source, device, target, path).
 * Pageview conta visitantes unicos; click conta eventos, como no original.
 */
function breakdown(string $siteId, string $start, string $end, string $column, string $type, ?int $limit): array
{
    static $permitidas = [
        'source' => 1, 'device' => 1, 'target' => 1, 'path' => 1,
        'country' => 1, 'region' => 1, 'city' => 1,
    ];
    if (!isset($permitidas[$column])) {
        throw new InvalidArgumentException('coluna nao permitida: ' . $column);
    }

    $agg = $type === 'pageview' ? 'COUNT(DISTINCT visitor)' : 'COUNT(*)';
    $sql = 'SELECT `' . $column . '` AS label, ' . $agg . ' AS value
              FROM site_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ? AND type = ?
               AND `' . $column . '` IS NOT NULL
             GROUP BY `' . $column . '`
             ORDER BY value DESC, label ASC';
    if ($limit !== null) {
        $sql .= ' LIMIT ' . (int) $limit;
    }

    $st = db()->prepare($sql);
    $st->execute([$siteId, $start, $end, $type]);

    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = ['label' => $r['label'], 'value' => (int) $r['value']];
    }
    return $out;
}

/** Serie diaria, com os dias sem evento preenchidos com zero. */
function daily_series(string $siteId, array $p): array
{
    $sql = 'SELECT DATE(CONVERT_TZ(created_at, ?, ?))                   AS day,
                   SUM(type = ?)                                        AS pageviews,
                   COUNT(DISTINCT CASE WHEN type = ? THEN visitor END)  AS visitors,
                   SUM(type = ?)                                        AS clicks
              FROM site_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ?
             GROUP BY day';

    $st = db()->prepare($sql);
    $st->execute(['+00:00', TZ_OFFSET, 'pageview', 'pageview', 'click', $siteId, $p['start'], $p['end']]);

    $byDay = [];
    foreach ($st->fetchAll() as $r) {
        $byDay[$r['day']] = [
            'pageviews' => (int) $r['pageviews'],
            'visitors'  => (int) $r['visitors'],
            'clicks'    => (int) $r['clicks'],
        ];
    }

    $zero = ['pageviews' => 0, 'visitors' => 0, 'clicks' => 0];
    $out  = [];
    for ($i = 0; $i < $p['days']; $i++) {
        $day   = $p['d1']->modify('+' . $i . ' day')->format('Y-m-d');
        $out[] = ['day' => $day] + ($byDay[$day] ?? $zero);
    }
    return $out;
}

/** Equivale a public.site_metrics(uuid, date, date). */
function site_metrics(string $siteId, string $from, string $to): array
{
    $p = period_bounds($from, $to);

    return [
        'from'     => $p['from'],
        'to'       => $p['to'],
        'totals'   => totals_for($siteId, $p['start'],  $p['end']),
        'previous' => totals_for($siteId, $p['pstart'], $p['start']),
        'daily'    => daily_series($siteId, $p),
        'sources'  => breakdown($siteId, $p['start'], $p['end'], 'source', 'pageview', 8),
        'devices'  => breakdown($siteId, $p['start'], $p['end'], 'device', 'pageview', null),
        'targets'  => breakdown($siteId, $p['start'], $p['end'], 'target', 'click',    null),
        'pages'    => breakdown($siteId, $p['start'], $p['end'], 'path',   'pageview', 8),
        // Localizacao aproximada (ver sql/003_geoip.sql). Eventos sem
        // resolucao ficam NULL e sao excluidos pelo breakdown().
        'countries' => breakdown($siteId, $p['start'], $p['end'], 'country', 'pageview', 8),
        'regions'   => breakdown($siteId, $p['start'], $p['end'], 'region',  'pageview', 8),
        'cities'    => breakdown($siteId, $p['start'], $p['end'], 'city',    'pageview', 8),
    ];
}

/** Equivale a public.admin_overview(date, date). Exige admin (checado no router). */
function admin_overview(string $from, string $to): array
{
    $p = period_bounds($from, $to);

    $sql = 'SELECT s.id AS site_id, s.name AS site, s.url, c.name AS client,
                   s.plan, s.status, s.renews_at, s.tracking_key,
                   COALESCE(m.pageviews, 0) AS pageviews,
                   COALESCE(m.visitors,  0) AS visitors,
                   COALESCE(m.clicks,    0) AS clicks,
                   -- pais predominante no periodo; NULL se nada foi resolvido
                   (SELECT e.country FROM site_events e
                     WHERE e.site_id = s.id AND e.country IS NOT NULL
                       AND e.created_at >= ? AND e.created_at < ?
                     GROUP BY e.country
                     ORDER BY COUNT(DISTINCT e.visitor) DESC, e.country
                     LIMIT 1) AS top_country
              FROM sites s
              JOIN clients c ON c.id = s.client_id
              LEFT JOIN (
                   SELECT site_id,
                          SUM(type = ?)                                       AS pageviews,
                          COUNT(DISTINCT CASE WHEN type = ? THEN visitor END) AS visitors,
                          SUM(type = ?)                                       AS clicks
                     FROM site_events
                    WHERE created_at >= ? AND created_at < ?
                    GROUP BY site_id
              ) m ON m.site_id = s.id
             ORDER BY c.name, s.name';

    $st = db()->prepare($sql);
    // 1-2: subconsulta de top_country (aparece antes no SQL); 3-7: agregados.
    $st->execute([
        $p['start'], $p['end'],
        'pageview', 'pageview', 'click', $p['start'], $p['end'],
    ]);

    $out = [];
    foreach ($st->fetchAll() as $r) {
        $r['pageviews'] = (int) $r['pageviews'];
        $r['visitors']  = (int) $r['visitors'];
        $r['clicks']    = (int) $r['clicks'];
        $out[]          = $r;
    }
    return $out;
}
