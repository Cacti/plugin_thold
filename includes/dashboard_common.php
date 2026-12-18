<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Shared building blocks for the Threshold Dashboard: the Card API asset
 * loading, value formatters, the card chrome, the .cc* chart markup, layout
 * and refresh persistence and the toolbar. Cloned from the Service Check,
 * MikroTik and APC UPS dashboards so every Card API dashboard behaves the
 * same way.
 *
 * Charts that need no geometry (tiles, ring, statistic, pills, stacked bar,
 * gauge, distribution rows) are written as the stable .cc* markup, so they
 * render on every supported Cacti with the bundled stylesheet. The donut and
 * column charts call the core helper when this Cacti ships it and fall back to
 * plugin markup otherwise; the multi-line chart is always drawn by the plugin
 * so a bucket without events stays on the zero line rather than being joined.
 */

/**
 * Emit the dashboard stylesheets: the shared Card API chrome and chart widgets
 * (only when the running Cacti core does not ship them) and the dashboard's
 * own rules.
 *
 * @return void
 */
function thold_dash_print_css(): void {
	global $config;

	// The bundled copies load only on cores lacking them.
	// @codeCoverageIgnoreStart
	if (!file_exists($config['base_path'] . '/include/css/cards.css')) {
		print get_md5_include_css('plugins/thold/css/cards.css');
	}

	if (!file_exists($config['base_path'] . '/include/css/card-widgets.css')) {
		print get_md5_include_css('plugins/thold/css/card-widgets.css');
	}
	// @codeCoverageIgnoreEnd

	print get_md5_include_css('plugins/thold/css/dashboard.css');
}

/**
 * Emit the Card API controller (only when core does not ship it) and the
 * dashboard adapter.
 *
 * @return void
 */
function thold_dash_print_scripts(): void {
	global $config;

	// The bundled copy loads only on cores lacking it.
	// @codeCoverageIgnoreStart
	if (!file_exists($config['base_path'] . '/include/js/cards.js')) {
		print '<script type="text/javascript" ' . plugin_thold_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/thold/js/cards.js?v=' . filemtime($config['base_path'] . '/plugins/thold/js/cards.js') . '"></script>';
	}
	// @codeCoverageIgnoreEnd

	print '<script type="text/javascript" ' . plugin_thold_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/thold/js/thold_dashboard.js?v=' . filemtime($config['base_path'] . '/plugins/thold/js/thold_dashboard.js') . '"></script>';
}

/**
 * Format a number with the user's locale.
 *
 * @param mixed $value    The value.
 * @param int   $decimals Decimal places.
 *
 * @return string The formatted number, or 'N/A' for an unknown value.
 */
function thold_dash_num(mixed $value, int $decimals = 0): string {
	if ($value === null || !is_numeric($value) || !is_finite((float) $value)) {
		return __('N/A', 'thold');
	}

	return number_format_i18n((float) $value, $decimals);
}

/**
 * Format a percentage, keeping one decimal place unless the value is whole.
 *
 * @param float|null $pct The percentage.
 *
 * @return string The formatted percentage, or 'N/A' when unknown.
 */
function thold_dash_pct(?float $pct): string {
	if ($pct === null || !is_finite($pct)) {
		return __('N/A', 'thold');
	}

	return number_format_i18n($pct, (floor($pct) == $pct) ? 0 : 1) . '%';
}

/**
 * Format an elapsed time in seconds as its two largest units (e.g. '3d 4h').
 *
 * @param mixed $seconds The elapsed time.
 *
 * @return string The duration, or 'N/A' when unknown or negative.
 */
function thold_dash_duration(mixed $seconds): string {
	if (!is_numeric($seconds) || $seconds < 0) {
		return __('N/A', 'thold');
	}

	$seconds = (int) $seconds;
	$parts   = [];

	foreach (['d' => 86400, 'h' => 3600, 'm' => 60, 's' => 1] as $unit => $size) {
		if ($seconds >= $size || ($size === 1 && !cacti_sizeof($parts))) {
			$parts[]  = thold_dash_duration_unit(intdiv($seconds, $size), $unit);
			$seconds %= $size;
		}

		if (cacti_sizeof($parts) === 2) {
			break;
		}
	}

	return implode(' ', $parts);
}

/**
 * Format an amount of one duration unit.
 *
 * @param int    $amount The amount.
 * @param string $unit   'd', 'h', 'm' or 's'.
 *
 * @return string
 */
function thold_dash_duration_unit(int $amount, string $unit): string {
	switch ($unit) {
		case 'd':
			return __('%dd', $amount, 'thold');
		case 'h':
			return __('%dh', $amount, 'thold');
		case 'm':
			return __('%dm', $amount, 'thold');
	}

	return __('%ds', $amount, 'thold');
}

/**
 * Normalise a severity token to a shared .cc* modifier suffix, exactly as core
 * card_severity() does, so the plugin markup matches the core helpers.
 *
 * @param string $severity up|good, warn|warning|recovering, down|bad|error, or
 *                         anything else for neutral.
 *
 * @return string 'up', 'warn', 'down' or 'none'.
 */
function thold_dash_sev(string $severity): string {
	switch (strtolower(trim($severity))) {
		case 'up':
		case 'good':
			return 'up';
		case 'warn':
		case 'warning':
		case 'recovering':
			return 'warn';
		case 'down':
		case 'bad':
		case 'error':
			return 'down';
		default:
			return 'none';
	}
}

/**
 * Clamp a value to a 0-100 percentage; unknown values count as 0.
 *
 * @param mixed $value The value.
 *
 * @return float
 */
function thold_dash_clamp(mixed $value): float {
	$value = is_numeric($value) ? (float) $value : 0.0;

	return is_finite($value) ? max(0.0, min(100.0, $value)) : 0.0;
}

/**
 * Format a coordinate or percentage for inline CSS/SVG.
 *
 * @param float $value The value.
 *
 * @return string
 */
function thold_dash_fmt(float $value): string {
	return number_format($value, 2, '.', '');
}

/**
 * Render an empty-state message.
 *
 * @param string $message The message.
 *
 * @return string
 */
function thold_dash_empty(string $message): string {
	return '<p class="ccEmpty">' . html_escape($message) . '</p>';
}

/**
 * Wrap a card body in the shared card chrome (drag handle, title and the
 * expand/collapse/maximize/refresh/remove tools). The hint states what the
 * card measures and over which period, so a live snapshot is never mistaken
 * for a timespan figure.
 *
 * @param string $key        The card identifier (data-card).
 * @param string $title      The card title.
 * @param int    $span       The column span (out of 8).
 * @param bool   $expandable Whether the card clips with a "show more" control.
 * @param bool   $expanded   Whether it opens expanded.
 * @param string $state      Header severity accent.
 * @param string $hint       What the card shows and over which period.
 * @param string $body       The card body HTML.
 *
 * @return string The card HTML.
 */
function thold_dash_card_chrome(string $key, string $title, int $span, bool $expandable, bool $expanded, string $state, string $hint, string $body): string {
	$tool = function (string $name, string $label, string $icon): string {
		return '<button type="button" class="ccTool" data-tool="' . $name . '" aria-label="' . html_escape($label) . '" title="' . html_escape($label) . '"><i class="fas ' . $icon . '" aria-hidden="true"></i></button>';
	};

	$tools = '';

	if ($expandable) {
		$tools .= $tool('expand', __('Show more', 'thold'), 'fa-chevron-down');
		$tools .= $tool('collapse', __('Show less', 'thold'), 'fa-chevron-up');
	}

	$tools .= $tool('maximize', __('Open in a dialog', 'thold'), 'fa-window-maximize');
	$tools .= $tool('refresh', __('Refresh', 'thold'), 'fa-sync-alt');
	$tools .= $tool('remove', __('Remove from page', 'thold'), 'fa-times');

	$classes = 'ccCard ccW' . max(1, min(8, $span));

	if ($expandable) {
		$classes .= ' ccCardExpandable';
	}

	if ($expanded) {
		$classes .= ' ccCardExpanded';
	}

	return '<section class="' . $classes . '" data-card="' . html_escape($key) . '" data-severity="' . thold_dash_sev($state) . '"'
		. ($expandable ? ' data-expandable="1"' : '')
		. ' data-expanded="' . ($expanded ? '1' : '0') . '">'
		. '<header class="ccCardHeader">'
		. '<button type="button" class="ccDrag" aria-label="' . __esc('Drag to reorder card', 'thold') . '"><i class="fas fa-bars" aria-hidden="true"></i></button>'
		. '<h2 class="ccTitle" title="' . html_escape($hint) . '">' . html_escape($title) . '</h2>'
		. '<span class="ccTools">' . $tools . '</span>'
		. '</header>'
		. '<div class="ccCardBody">'
		. ($hint !== '' ? '<p class="tholdDashHint">' . html_escape($hint) . '</p>' : '')
		. $body
		. '</div>'
		. '</section>';
}

/**
 * Render a grid of status tiles (.ccTiles). Each tile is an array of 'value',
 * 'label' and optional 'severity', 'title' (a tooltip) and 'href'.
 *
 * @param array $tiles The tiles.
 *
 * @return string
 */
function thold_dash_tiles(array $tiles): string {
	$html = '<div class="ccTiles">';

	foreach ($tiles as $tile) {
		$title = isset($tile['title']) ? ' title="' . html_escape((string) $tile['title']) . '"' : '';
		$class = 'ccTile ccTile--' . thold_dash_sev((string) ($tile['severity'] ?? ''));
		$inner = '<span class="ccTileValue">' . html_escape((string) ($tile['value'] ?? '')) . '</span>'
			. '<span class="ccTileLabel">' . html_escape((string) ($tile['label'] ?? '')) . '</span>';

		if (isset($tile['href'])) {
			$html .= '<a class="' . $class . ' tholdDashTileLink" href="' . html_escape((string) $tile['href']) . '"' . $title . '>' . $inner . '</a>';
		} else {
			$html .= '<div class="' . $class . '"' . $title . '>' . $inner . '</div>';
		}
	}

	return $html . '</div>';
}

/**
 * Render a radial progress ring (.ccRing), drawn by the stylesheet from
 * --cc-pct.
 *
 * @param float  $percent      The value, 0-100.
 * @param string $center_label The large label inside the ring.
 * @param string $sub_label    Optional smaller label beneath it.
 * @param string $severity     Severity token colouring the arc.
 *
 * @return string
 */
function thold_dash_ring(float $percent, string $center_label, string $sub_label = '', string $severity = 'none'): string {
	return '<div class="ccRing ccRing--' . thold_dash_sev($severity) . '" style="--cc-pct:' . thold_dash_fmt(thold_dash_clamp($percent)) . '">'
		. '<span class="ccRingValue">' . html_escape($center_label) . '</span>'
		. ($sub_label !== '' ? '<span class="ccRingSub">' . html_escape($sub_label) . '</span>' : '')
		. '</div>';
}

/**
 * Render a statistic with an optional change since the previous period. The
 * verdict is given as a "Better"/"Worse" tooltip and as screen-reader text, so
 * it does not rest on colour alone.
 *
 * @param string     $value            The formatted value.
 * @param string     $label            The caption.
 * @param float|null $delta            Change in percent, or null for none.
 * @param bool       $higher_is_better Whether a rise is good.
 *
 * @return string
 */
function thold_dash_stat(string $value, string $label, ?float $delta = null, bool $higher_is_better = true): string {
	$html = '<div class="ccStat">'
		. '<span class="ccStatValue">' . html_escape($value) . '</span>'
		. '<span class="ccStatLabel">' . html_escape($label) . '</span>';

	if ($delta !== null && is_finite($delta)) {
		$change = number_format(abs($delta), 1, '.', '');

		if ($change === '0.0') {
			$html .= '<span class="ccStatDelta ccStatDelta--none">0.0%</span>';
		} else {
			$sev     = (($delta > 0) === $higher_is_better) ? 'up' : 'down';
			$verdict = ($sev === 'up') ? __('Better', 'thold') : __('Worse', 'thold');

			$html .= '<span class="ccStatDelta ccStatDelta--' . $sev . '" title="' . html_escape($verdict) . '">'
				. '<span aria-hidden="true">' . ($delta > 0 ? '&#9650;' : '&#9660;') . '</span> '
				. ($delta > 0 ? '+' : '-') . $change . '%'
				. '<span class="tholdDashSrOnly"> ' . html_escape($verdict) . '</span></span>';
		}
	}

	return $html . '</div>';
}

/**
 * The change between two counts as a percentage of the earlier one.
 *
 * @param int $current  The count in the current period.
 * @param int $previous The count in the previous period of the same length.
 *
 * @return float|null Null when there is no earlier figure to compare with.
 */
function thold_dash_delta(int $current, int $previous): ?float {
	if ($previous <= 0) {
		return null;
	}

	return ($current - $previous) / $previous * 100;
}

/**
 * Render a small status pill (.ccPill).
 *
 * @param string $text     The pill text.
 * @param string $severity Severity token.
 *
 * @return string
 */
function thold_dash_pill(string $text, string $severity): string {
	return '<span class="ccPill ccPill--' . thold_dash_sev($severity) . '">' . html_escape($text) . '</span>';
}

/**
 * Render a stacked proportion bar with a chip legend from counts. Each segment
 * is an array of 'count', 'severity' and 'label'; the legend carries the
 * counts so the bar does not rest on colour alone.
 *
 * @param array $segments The segments.
 *
 * @return string '' when every count is zero.
 */
function thold_dash_stack(array $segments): string {
	$total = 0;

	foreach ($segments as $segment) {
		$total += max(0, (int) $segment['count']);
	}

	if ($total === 0) {
		return '';
	}

	$bar   = '';
	$chips = '';

	foreach ($segments as $segment) {
		$count = max(0, (int) $segment['count']);
		$sev   = thold_dash_sev((string) $segment['severity']);
		$text  = $segment['label'] . ' (' . number_format_i18n($count, 0) . ')';

		if ($count > 0) {
			$bar .= '<span class="ccStackSeg ccStackSeg--' . $sev . '" style="width:' . thold_dash_fmt($count / $total * 100) . '%" title="' . html_escape($text) . '"></span>';
			$chips .= '<span><span class="ccStackChip ccStackChip--' . $sev . '"></span>' . html_escape($text) . '</span>';
		}
	}

	return '<div class="ccStack">' . $bar . '</div><div class="ccStackLegend">' . $chips . '</div>';
}

/**
 * Render a half-circle gauge (.ccGauge) with optional tick marks.
 *
 * @param float  $percent      The fill, 0-100.
 * @param string $center_label The large label under the arc.
 * @param string $sub_label    An optional caption.
 * @param string $severity     Severity token colouring the arc.
 * @param array  $ticks        Percentages (0-100) to mark across the arc.
 *
 * @return string
 */
function thold_dash_gauge(float $percent, string $center_label, string $sub_label, string $severity, array $ticks = []): string {
	$dash = thold_dash_fmt(thold_dash_clamp($percent));

	$html = '<div class="ccGauge">'
		. '<svg class="ccGaugeSvg" viewBox="0 0 120 68" role="img" aria-label="' . html_escape(trim($center_label . ' ' . $sub_label)) . '">'
		. '<path class="ccGaugeTrack" d="M10 60 A50 50 0 0 1 110 60" fill="none" pathLength="100" />';

	// a zero-length dash still paints the round line cap as a dot
	if ($dash !== '0.00') {
		$html .= '<path class="ccGaugeValue ccGaugeValue--' . thold_dash_sev($severity) . '" d="M10 60 A50 50 0 0 1 110 60" fill="none" pathLength="100" stroke-dasharray="' . $dash . ' 100" />';
	}

	foreach ($ticks as $tick) {
		$angle = M_PI * (1 - thold_dash_clamp($tick) / 100);

		$html .= sprintf('<line class="ccGaugeTick" x1="%.2F" y1="%.2F" x2="%.2F" y2="%.2F" />',
			60 + 43 * cos($angle), 60 - 43 * sin($angle), 60 + 57 * cos($angle), 60 - 57 * sin($angle));
	}

	return $html . '</svg><div class="ccGaugeText">'
		. '<span class="ccGaugeValueText">' . html_escape($center_label) . '</span>'
		. ($sub_label !== '' ? '<span class="ccGaugeSub">' . html_escape($sub_label) . '</span>' : '')
		. '</div></div>';
}

/**
 * Render ranked distribution rows (.ccDist*): label, bar and value text.
 *
 * @param array $rows Each: 'label', 'value', optional 'display' and 'severity'.
 *
 * @return string
 */
function thold_dash_distribution(array $rows): string {
	$max = 0.0;

	foreach ($rows as $row) {
		$max = max($max, (float) $row['value']);
	}

	$max  = $max > 0 ? $max : 1.0;
	$html = '';

	foreach ($rows as $row) {
		$label = (string) $row['label'];
		$sev   = thold_dash_sev((string) ($row['severity'] ?? ''));

		$html .= '<div class="ccDistRow"><span class="ccDistLabel" title="' . html_escape($label) . '">' . html_escape($label) . '</span>'
			. '<span class="ccDistTrack"><span class="ccDistFill ccDistFill--' . $sev . '" style="width:' . thold_dash_fmt(max(0.0, (float) $row['value']) / $max * 100) . '%"></span></span>'
			. '<span class="ccDistValue">' . html_escape((string) ($row['display'] ?? $row['value'])) . '</span>'
			. '</div>';
	}

	return $html;
}

/**
 * Render a donut of proportions with core card_donut() when this Cacti ships
 * it, otherwise as distribution rows that carry the same breakdown.
 *
 * @param array  $segments     Each: 'count' and 'label'.
 * @param string $center_label The large label inside the ring.
 * @param string $sub_label    The caption beneath it.
 *
 * @return string '' when every count is zero.
 */
function thold_dash_donut(array $segments, string $center_label, string $sub_label): string {
	$total = 0;

	foreach ($segments as $segment) {
		$total += max(0, (int) $segment['count']);
	}

	if ($total === 0) {
		return '';
	}

	if (function_exists('card_donut')) {
		$parts = [];

		foreach ($segments as $segment) {
			$parts[] = [
				'percent' => max(0, (int) $segment['count']) / $total * 100,
				'label'   => $segment['label'] . ' (' . number_format_i18n((int) $segment['count'], 0) . ')',
			];
		}

		// Cacti's loadPageNoHeader() treats any response containing <title> as a
		// full page and keeps only its #main, so the donut's SVG segment tooltips
		// would blank the dashboard on a Site or timespan change. The legend and
		// the chart's accessible name carry the same breakdown.
		return (string) preg_replace('#<title>.*?</title>#s', '', card_donut($parts, $center_label, $sub_label, true));
	}

	$rows = [];

	foreach ($segments as $segment) {
		$rows[] = ['label' => $segment['label'], 'value' => (int) $segment['count'], 'display' => number_format_i18n((int) $segment['count'], 0)];
	}

	return thold_dash_distribution($rows);
}

/**
 * The SVG points of a trend line across a 100x28 viewBox.
 *
 * @param array<int, float> $points The samples keyed by position.
 * @param float             $min    The scale start.
 * @param float             $span   The scale width; zero draws a flat line.
 * @param int               $slots  The number of positions across the plot.
 *
 * @return string
 */
function thold_dash_polyline(array $points, float $min, float $span, int $slots): string {
	$last = max(1, $slots - 1);
	$line = [];

	foreach ($points as $index => $value) {
		$y      = ($span == 0) ? 14 : 26 - (($value - $min) / $span) * 24;
		$line[] = thold_dash_fmt($index / $last * 100) . ',' . thold_dash_fmt($y);
	}

	return implode(' ', $line);
}

/**
 * Render a column chart with core card_columns() when available, otherwise
 * the same .ccCols markup drawn by the plugin. Counts are never negative, so
 * the bars rise from a zero baseline.
 *
 * @param array  $values   The counts, oldest first.
 * @param string $label    Accessible name: what is counted and over which period.
 * @param string $severity Severity token colouring the bars.
 *
 * @return string
 */
function thold_dash_columns(array $values, string $label, string $severity): string {
	if (function_exists('card_columns')) {
		return card_columns($values, $label, $severity);
	}

	$values = array_map('floatval', array_values($values));

	if ($values === []) {
		return '<div class="ccCols ccCols--empty" role="img" aria-label="' . html_escape($label) . '"></div>';
	}

	$sev  = thold_dash_sev($severity);
	$high = max(1.0, max($values));
	$slot = 100 / cacti_count($values);
	$bars = '';

	foreach ($values as $index => $value) {
		$height = max(0.0, $value) / $high * 27;

		$bars .= '<rect class="ccColsBar ccColsBar--' . $sev . '" x="' . thold_dash_fmt(($index + 0.15) * $slot) . '" y="' . thold_dash_fmt(28 - $height)
			. '" width="' . thold_dash_fmt($slot * 0.7) . '" height="' . thold_dash_fmt($height) . '" />';
	}

	return '<div class="ccCols"><svg class="ccColsSvg" viewBox="0 0 100 28" preserveAspectRatio="none" role="img" aria-label="' . html_escape($label) . '">'
		. $bars . '<line class="ccColsBase" x1="0" y1="28" x2="100" y2="28" vector-effect="non-scaling-stroke" /></svg></div>';
}

/**
 * Render labeled count series in separate rows using a shared zero-based scale.
 *
 * @param array  $series Each: 'values' (counts, oldest first) and 'label'.
 * @param string $label  Accessible name of the chart.
 *
 * @return string
 */
function thold_dash_multiline(array $series, string $label): string {
	$high  = 0.0;
	$slots = 0;

	foreach ($series as $entry) {
		$slots = max($slots, cacti_count($entry['values']));
		$high  = max($high, cacti_sizeof($entry['values']) ? (float) max($entry['values']) : 0.0);
	}

	if ($slots < 2) {
		return '<div class="ccSpark ccSpark--empty" role="img" aria-label="' . html_escape($label) . '"></div>';
	}

	$rows = '';

	foreach (array_values($series) as $tone => $entry) {
		$class  = 's' . (($tone % 6) + 1);
		$points = array_map('floatval', array_values($entry['values']));
		$name   = html_escape((string) $entry['label']);

		$rows .= '<div class="tholdTrendRow"><span><span class="ccStackChip ccStackChip--' . $class . '"></span>' . $name . '</span>'
			. '<div class="ccSpark"><svg class="ccSparkSvg" viewBox="0 0 100 28" preserveAspectRatio="none" aria-hidden="true">'
			. '<polyline class="ccSparkLine ccSparkLine--' . $class . '" points="' . thold_dash_polyline($points, 0.0, max(1.0, $high), $slots) . '" fill="none" vector-effect="non-scaling-stroke" />'
			. '</svg></div></div>';
	}

	return '<div class="tholdTrend" role="group" aria-label="' . html_escape($label) . '">' . $rows . '</div>';
}

/**
 * Render a sortable table header cell (sorted client-side by the adapter).
 *
 * @param string $label   The header text.
 * @param bool   $numeric Sort numerically by data-sort-value.
 *
 * @return string
 */
function thold_dash_th(string $label, bool $numeric = false): string {
	return '<th class="tholdDashSortable' . ($numeric ? ' tholdDashNum' : '') . '"' . ($numeric ? ' data-sort="num"' : '') . '>' . html_escape($label) . '</th>';
}

/**
 * Render a numeric table cell carrying its raw sort value.
 *
 * @param string $display The formatted text.
 * @param mixed  $raw     The numeric sort value.
 *
 * @return string
 */
function thold_dash_num_td(string $display, mixed $raw): string {
	$sort = ($raw !== null && is_numeric($raw)) ? (string) (float) $raw : '';

	return '<td class="tholdDashNum" data-sort-value="' . $sort . '">' . html_escape($display) . '</td>';
}

/**
 * Whether the current request is a CSRF-validated POST.
 *
 * @return bool
 */
function thold_dash_valid_post(): bool {
	return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && function_exists('csrf_check') && csrf_check(false);
}

/**
 * Encode a JSON response document.
 *
 * @param array $data The document.
 *
 * @return string
 */
function thold_dash_json(array $data): string {
	return (string) json_encode($data);
}

/**
 * Validate a saved layout against the cards currently available. With no
 * usable saved layout every available card is shown in its default order.
 * Cards that were not available when the layout was saved are appended
 * unless the user removed them.
 *
 * @param mixed    $saved     The decoded saved layout (order, expanded, removed).
 * @param string[] $available The available card keys in default order.
 *
 * @return array{order: string[], expanded: array<string, bool>}
 */
function thold_dash_layout_normalize(mixed $saved, array $available): array {
	if (!is_array($saved) || !isset($saved['order']) || !is_array($saved['order'])) {
		return ['order' => $available, 'expanded' => []];
	}

	$order = [];

	foreach ($saved['order'] as $key) {
		if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
			$order[] = $key;
		}
	}

	if (isset($saved['removed']) && is_array($saved['removed'])) {
		foreach ($available as $key) {
			if (!in_array($key, $order, true) && !in_array($key, $saved['removed'], true) && !in_array($key, $saved['order'], true)) {
				$order[] = $key;
			}
		}
	}

	$expanded = [];

	if (isset($saved['expanded']) && is_array($saved['expanded'])) {
		foreach ($saved['expanded'] as $key => $on) {
			if ($on && in_array((string) $key, $order, true)) {
				$expanded[(string) $key] = true;
			}
		}
	}

	return ['order' => $order, 'expanded' => $expanded];
}

/**
 * Read the posted layout (card order and expanded state), validated against
 * the available cards. Every available card missing from the posted order is
 * recorded as removed.
 *
 * @param string[] $available The available card keys.
 *
 * @return array{order: string[], expanded: array<string, bool>, removed: string[]}
 */
function thold_dash_layout_posted(array $available): array {
	$posted = json_decode(isset_request_var('layout') ? (string) get_nfilter_request_var('layout') : '', true);

	if (!is_array($posted) || !isset($posted['order']) || !is_array($posted['order'])) {
		$layout = ['order' => [], 'expanded' => []];
	} else {
		$layout = thold_dash_layout_normalize(['order' => $posted['order'], 'expanded' => $posted['expanded'] ?? []], $available);
	}

	$layout['removed'] = array_values(array_diff($available, $layout['order']));

	return $layout;
}

/**
 * Merge a layout posted for one Site scope into the saved layout shared by
 * every scope. The current scope's cards take, in their new order, the
 * positions its cards held in the saved order, so cards of other scopes keep
 * both their positions and their expanded state.
 *
 * @param array $layout    The posted layout (order, expanded, removed).
 * @param mixed $previous  The decoded saved layout.
 * @param array $available The current scope's card keys.
 *
 * @return array{order: string[], expanded: array<string, bool>, removed: string[]}
 */
function thold_dash_layout_merge(array $layout, mixed $previous, array $available): array {
	if (!is_array($previous)) {
		return $layout;
	}

	$list = function (string $name) use ($previous): array {
		return array_values(array_filter(isset($previous[$name]) && is_array($previous[$name]) ? $previous[$name] : [], 'is_string'));
	};

	$order = [];
	$next  = 0;

	foreach (array_unique($list('order')) as $key) {
		if (!in_array($key, $available, true)) {
			$order[] = $key;
		} elseif ($next < cacti_sizeof($layout['order'])) {
			$order[] = $layout['order'][$next++];
		}
	}

	$order    = array_merge($order, array_slice($layout['order'], $next));
	$expanded = $layout['expanded'];

	foreach ((isset($previous['expanded']) && is_array($previous['expanded']) ? $previous['expanded'] : []) as $key => $on) {
		if ($on && !in_array((string) $key, $available, true) && in_array((string) $key, $order, true)) {
			$expanded[(string) $key] = true;
		}
	}

	$removed = $layout['removed'];

	foreach ($list('removed') as $key) {
		if (!in_array($key, $available, true) && !in_array($key, $removed, true)) {
			$removed[] = $key;
		}
	}

	return ['order' => $order, 'expanded' => $expanded, 'removed' => $removed];
}

/**
 * Persist a posted layout under a settings_user name.
 *
 * @param string   $setting   The settings_user name.
 * @param string[] $available The available card keys.
 *
 * @return string A JSON status document.
 */
function thold_dash_layout_store(string $setting, array $available): string {
	$merged = thold_dash_layout_merge(thold_dash_layout_posted($available), json_decode((string) read_user_setting($setting, '', true), true), $available);
	$value  = (string) json_encode($merged);

	// settings_user values are capped, so forget the other scopes' positions first
	if (strlen($value) > 2000) {
		$merged['order']    = array_values(array_intersect($merged['order'], $available));
		$merged['expanded'] = array_intersect_key($merged['expanded'], array_flip($available));
		$value              = (string) json_encode($merged);
	}

	if (strlen($value) > 2000) {
		return thold_dash_json(['error' => __('This dashboard has too many cards to save its layout.', 'thold')]);
	}

	set_user_setting($setting, $value);

	return thold_dash_json(['ok' => true]);
}

/**
 * The auto-refresh intervals the picker offers: Cacti's page refresh
 * intervals when available, plus 0 for no refresh.
 *
 * @return array<int, string>
 */
function thold_dash_refresh_intervals(): array {
	global $page_refresh_interval;

	$intervals = [0 => __('No Refresh', 'thold')];
	$source    = (is_array($page_refresh_interval) && cacti_sizeof($page_refresh_interval)) ? $page_refresh_interval : [
		30  => __('%d Seconds', 30, 'thold'),
		60  => __('1 Minute', 'thold'),
		300 => __('%d Minutes', 5, 'thold'),
	];

	foreach ($source as $seconds => $text) {
		if ((int) $seconds > 0) {
			$intervals[(int) $seconds] = (string) $text;
		}
	}

	return $intervals;
}

/**
 * Persist the posted auto-refresh interval for the current user. Accepts only
 * a CSRF-validated POST carrying an interval the picker offers (0 = off).
 *
 * @param string $setting The settings_user name to store the interval under.
 *
 * @return string A JSON status document.
 */
function thold_dash_refresh_save(string $setting): string {
	if (!thold_dash_valid_post()) {
		return thold_dash_json(['error' => __('Invalid request. Please try again.', 'thold')]);
	}

	$posted = isset_request_var('refresh') ? (string) get_nfilter_request_var('refresh') : '';

	if (!preg_match('/^[0-9]+$/', $posted) || !array_key_exists((int) $posted, thold_dash_refresh_intervals())) {
		return thold_dash_json(['error' => __('Invalid refresh interval.', 'thold')]);
	}

	set_user_setting($setting, (int) $posted);

	return thold_dash_json(['ok' => true]);
}

/**
 * The page timer Cacti's footer arms when no page refresh is set, so the
 * adapter can restore it once the dashboard has left the screen.
 *
 * @return array{seconds: int, page: string, logout: bool}
 */
function thold_dash_core_timer(): array {
	global $config;

	// Mirrors include/global_session.php: remembered sessions, the guest user
	// and Basic authentication never time out, a console user's own auto
	// logout time applies, and otherwise the session lifetime.
	$never  = ['seconds' => 99999999, 'page' => '', 'logout' => false];
	$logout = $config['url_path'] . 'logout.php?action=timeout';

	if (read_config_option('auth_cache_enabled') == 'on' && !empty($_SESSION['cacti_remembers'])) {
		$timer = $never;
	} elseif (read_user_setting('user_auto_logout_time') > 0 && is_realm_allowed(8)) {
		$timer = ['seconds' => (int) read_user_setting('user_auto_logout_time'), 'page' => $logout, 'logout' => true];
	} else {
		$timer = ['seconds' => (int) ini_get('session.gc_maxlifetime'), 'page' => $logout, 'logout' => true];
	}

	$guest = isset($_SESSION['sess_user_id']) && $_SESSION['sess_user_id'] == read_config_option('guest_user');

	if ($guest || read_config_option('auth_method') == 2) {
		$timer = $never;
	}

	return $timer;
}

/**
 * Arm Cacti's page refresh for the dashboard (refreshed in place by the
 * adapter).
 *
 * @param int    $seconds The interval; 0 or less leaves Cacti's default timer.
 * @param string $page    The URL Cacti re-fetches on each tick.
 *
 * @return void
 */
function thold_dash_print_refresh(int $seconds, string $page): void {
	if ($seconds <= 0 || !function_exists('set_page_refresh')) {
		return;
	}

	set_page_refresh([
		'seconds' => $seconds,
		'page'    => $page,
		'logout'  => 'false'
	]);
}

/**
 * Whether Cacti core ships select2, whose applySkin() renders a
 * select2-multi-count multiple select as an "N Selected" control; older
 * releases use jQuery UI MultiSelect instead.
 *
 * @return bool
 */
function thold_dash_select2_multi(): bool {
	global $config;

	return file_exists($config['base_path'] . '/include/js/select2.js');
}

/**
 * Print the toolbar above the grid: the multi-select Site filter, the
 * timespan presets and custom From/To range, the add-card catalogue and the
 * refresh controls.
 *
 * @param array    $site    The Site filter: options (value => label) and selected (values).
 * @param array    $window  The resolved timespan window (see thold_dash_window()).
 * @param string[] $absent  Card keys not currently on the page.
 * @param array    $meta    The card registry (key => title, ...).
 * @param int      $refresh The current auto-refresh interval.
 *
 * @return void
 */
function thold_dash_toolbar(array $site, array $window, array $absent, array $meta, int $refresh): void {
	global $graph_timespans;

	$selected = array_map('strval', $site['selected']);

	print '<div class="ccToolbar tholdDashToolbar">';

	// Cacti core's applySkin() turns select2-multi-count into its select2 "N Selected" control.
	print '<label class="ccToolbarLabel" for="site">' . __esc('Site', 'thold') . '</label>';
	print '<select id="site" class="tholdSiteFilter ' . (thold_dash_select2_multi() ? 'select2-multi-count' : 'multiselect') . '" multiple'
		. ' data-url="thold_graph.php?action=dashboard&amp;site="'
		. ' data-select-all-value="-1"'
		. ' data-select-all-text="' . __esc('All Sites', 'thold') . '"'
		. ' data-select-count-text="' . __esc('Selected', 'thold') . '"'
		. ' data-selected-text="' . __esc('# Selected', 'thold') . '">';

	foreach ($site['options'] as $value => $label) {
		print '<option value="' . html_escape((string) $value) . '"' . (in_array((string) $value, $selected, true) ? ' selected' : '') . '>' . html_escape($label) . '</option>';
	}

	print '</select>';

	print '<label class="ccToolbarLabel" for="thold_dashboard_timespan">' . __esc('Timespan', 'thold') . '</label>';
	print '<select id="thold_dashboard_timespan" class="tholdDashTimespan">';

	if ($window['custom']) {
		print '<option value="0" selected>' . __esc('Custom', 'thold') . '</option>';
	}

	foreach ((is_array($graph_timespans) ? $graph_timespans : []) as $key => $text) {
		print '<option value="' . (int) $key . '"' . (!$window['custom'] && $window['preset'] === (int) $key ? ' selected' : '') . '>' . html_escape($text) . '</option>';
	}

	print '</select>';

	print '<span class="tholdDashRange">';
	print '<label class="ccToolbarLabel" for="thold_dashboard_date1">' . __esc('From', 'thold') . '</label>';
	print '<input type="text" id="thold_dashboard_date1" class="tholdDashDate" size="16" value="' . html_escape(date('Y-m-d H:i', $window['begin'])) . '">';
	print '<label class="ccToolbarLabel" for="thold_dashboard_date2">' . __esc('To', 'thold') . '</label>';
	print '<input type="text" id="thold_dashboard_date2" class="tholdDashDate" size="16" value="' . html_escape(date('Y-m-d H:i', $window['end'])) . '">';
	print '<button type="button" id="thold_dashboard_range" class="ui-button ui-corner-all ui-widget">' . __esc('Apply', 'thold') . '</button>';
	print '</span>';

	print '<label class="ccToolbarLabel" for="thold_dashboard_add">' . __esc('Add card', 'thold') . '</label>';
	print '<select id="thold_dashboard_add" class="ccAdd"' . ($absent === [] ? ' disabled' : '') . '><option value="">' . __esc('Add a card…', 'thold') . '</option>';

	foreach ($absent as $key) {
		print '<option value="' . html_escape($key) . '">' . html_escape($meta[$key]['title']) . '</option>';
	}

	print '</select>';

	print '<div class="ccRefresh">';
	print '<label class="ccToolbarLabel" for="thold_dashboard_refresh">' . __esc('Refresh', 'thold') . '</label>';
	print '<select id="thold_dashboard_refresh" class="ccRefreshInterval">';

	foreach (thold_dash_refresh_intervals() as $seconds => $text) {
		print '<option value="' . $seconds . '"' . ($refresh === $seconds ? ' selected' : '') . '>' . html_escape($text) . '</option>';
	}

	print '</select>';
	print '<button type="button" id="thold_dashboard_refresh_now" class="ccTool" aria-label="' . __esc('Refresh all cards', 'thold') . '" title="' . __esc('Refresh all cards', 'thold') . '"><i class="fas fa-sync-alt" aria-hidden="true"></i></button>';
	print '</div>';
	print '<span class="tholdDashSaveStatus" role="status" aria-live="polite" hidden></span>';
	print '</div>';
}

/**
 * Print the add-card catalogue and start the adapter.
 *
 * @param array    $meta      The card registry.
 * @param string[] $available The available card keys.
 *
 * @return void
 */
function thold_dash_print_init(array $meta, array $available): void {
	$catalog = [];

	foreach ($available as $key) {
		$catalog[$key] = $meta[$key]['title'];
	}

	print '<div id="thold_dashboard_dialog" style="display:none"></div>';

	// JSON_HEX_* keeps a card title from breaking out of the inline <script>.
	print '<script type="text/javascript" ' . plugin_thold_csp_nonce() . '>var tholdDashCatalog = ' . json_encode($catalog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '; initTholdDashboard();</script>';
}
