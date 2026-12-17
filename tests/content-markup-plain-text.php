<?php
/**
 * CHROME=/usr/bin/google-chrome wp eval-file /absolute/path/to/tests/content-markup-plain-text.php
 * Needs Chrome or Chromium on the command line. Nothing is written to the site.
 *
 * Post authors can write .mpwpb_style markup and data-* attributes into any post, and
 * wp_kses_post() keeps encoded markup inside data-* values. The front-end scripts must
 * use those values as plain text, both when the page opens and when a visitor clicks.
 *
 * MPWPB_TEST_SOFT=1 logs every failure and keeps going.
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
	exit;
}
$chrome = getenv('CHROME') ?: '/usr/bin/google-chrome';
if (!is_executable($chrome)) {
	WP_CLI::error('Set CHROME to a Chrome or Chromium binary.');
}

$checks = 0;
$failed = 0;
$soft = (bool) getenv('MPWPB_TEST_SOFT');
$assert = static function ($condition, $message) use (&$checks, &$failed, $soft) {
	if (!$condition) {
		if (!$soft) {
			throw new RuntimeException($message);
		}
		$failed++;
		WP_CLI::log('FAIL ' . $message);
		return;
	}
	$checks++;
	WP_CLI::log('PASS ' . $message);
};

$plugin = dirname(__DIR__);
$run = static function ($content, $script) use ($chrome, $plugin) {
	$sources = array(
		ABSPATH . WPINC . '/js/jquery/jquery.js',
		ABSPATH . WPINC . '/js/jquery/ui/core.js',
		ABSPATH . WPINC . '/js/jquery/ui/datepicker.js',
		$plugin . '/mp_global/assets/select_2/select2.min.js',
		$plugin . '/mp_global/assets/mp_style/mpwpb_plugin_global.js',
		$plugin . '/assets/frontend/mpwpb_registration.js',
		$plugin . '/assets/frontend/mpwpb-booking-tree.js',
		$plugin . '/assets/frontend/mpwpb_recurring_booking.js',
	);
	$html = '<!DOCTYPE html><html><head><meta charset="utf-8"><script>window.ran=0;window.mpwpb_date_format="yy-mm-dd";window.mpwpb_date_format_without_year="mm-dd";'
		. 'window.mpwpb_empty_image_url="";window.mpwpb_num_of_decimal=2;window.mpwpb_currency_thousands_separator=",";window.mpwpb_currency_decimal=".";'
		. 'window.mpwpb_currency_position="left";window.mpwpb_currency_symbol="$";window.mpwpb_price_suffix="";window.mpwpb_ajax={ajax_url:"",nonce:""};window.alert=function(){};</script>';
	foreach ($sources as $source) {
		$html .= '<script src="' . esc_attr('file://' . $source) . '"></script>';
	}
	// The registration script also adds a stylesheet link from mpwpb_ajax.plugin_url; it is not needed here.
	$html .= '</head><body>' . $content . '<script>jQuery.fx.off=true;jQuery.ajax=function(){return jQuery.Deferred();};'
		. 'window.addEventListener("load",function(){setTimeout(function(){var r={onOpen:window.ran};var $=jQuery;try{' . $script . '}catch(e){r.error=String(e);}'
		. 'setTimeout(function(){r.ran=window.ran;document.title=JSON.stringify(r);},400);},400);});</script></body></html>';
	$file = wp_tempnam('mpwpb-markup') . '.html';
	file_put_contents($file, $html);
	$dom = shell_exec(escapeshellarg($chrome) . ' --headless=new --no-sandbox --disable-gpu --virtual-time-budget=6000 --dump-dom ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
	unlink($file);
	@unlink(substr($file, 0, -5));
	if (!preg_match('#<title>(.*?)</title>#s', (string) $dom, $match)) {
		return array('error' => 'No result from Chrome.');
	}
	return (array) json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
};

$payload = esc_attr('<img src="data:," onerror="window.ran=1">');
$tab = static function ($attributes, $inner = '', $class = '') {
	return '<div class="mpwpb_style"><div class="mpwpb_tabs"><div class="tabLists"><div id="t" class="' . $class . '" data-tabs-target="x" ' . $attributes . '>' . $inner . '</div></div><div class="tabsContent"></div></div></div>';
};
$click = '$("#t").trigger("click");$("#t").removeClass("active").trigger("click");';
$change = $click . '$("textarea").each(function(){if($(this).attr("data-value")){$(this).val($(this).attr("data-value"));}}).trigger("change");';

$cases = array(
	'data-open-text' => array($tab('data-text-change data-open-text="' . $payload . '"', '<span data-text>t</span>'), $click),
	'data-close-text' => array($tab('data-text-change data-open-text="A" data-close-text="' . $payload . '"', '<span data-text>A</span>'), $click),
	'data-href' => array($tab('data-href="javascript:void(window.ran=1)"', 't'), $click),
	'data-collapse-close-inside' => array($tab('data-collapse-target="y" data-collapse-close-inside="' . $payload . '"', 't'), $click),
	'data-input-text' => array($tab('', '<textarea data-input-text="k" data-value="' . $payload . '"></textarea>') . '<div data-input-change="k">x</div>', $change),
	'time slot data-date' => array('<div class="mpwpb_registration"><div class="mpwpb_date_time_area"><div data-radio-check="1" data-date="' . $payload . '">s</div></div><div class="mpwpb_summary_item" data-date="1"><h6>d</h6></div>' . $tab('', '<textarea name="mpwpb_date" data-value="1"></textarea>') . '</div>', $change),
	'extra service quantity' => array('<div class="mpwpb_registration"><div data-extra-service="e"><span class="ex_service_qty">x1</span></div><div class="mpwpb_extra_service_item">' . $tab('', '<textarea name="mpwpb_extra_service_type[]" data-value="e"></textarea><textarea name="mpwpb_extra_service_qty[]" data-value="' . $payload . '"></textarea>') . '</div></div>', $change),
	'data-remaining' => array('<div class="mpwpb-selected-summary-more is-open">' . $tab('data-remaining="' . $payload . '"', 't', 'mpwpb-selected-summary-more-btn') . '</div>', '$("#t").trigger("click").trigger("click");'),
	'select2 options' => array('<p class="mpwpb_select2" data-dropdown-parent="' . $payload . '">s</p>', ''),
);

try {
	foreach ($cases as $name => $case) {
		$stored = wp_kses_post($case[0]);
		$assert(substr_count($stored, 'data-') === substr_count($case[0], 'data-') && false === strpos($stored, '<img'), $name . ': WordPress stores the markup, encoded');
		$result = $run($stored, $case[1]);
		$assert(array_key_exists('ran', $result) && 0 === $result['onOpen'], $name . ': nothing runs when the page opens');
		$assert(array_key_exists('ran', $result) && 0 === $result['ran'], $name . ': nothing runs on click or change');
	}

	// The recurring type only comes from a ticked checkbox, which the booking form itself renders.
	$result = $run(
		'<div class="mpwpb_registration"><input type="checkbox" id="mpwpb_enable_recurring_booking" checked><input id="mpwpb_recurring_type" value="' . esc_attr('"><img src="data:," onerror="window.ran=1">') . '"><input id="mpwpb_recurring_count" value="3"><button class="mpwpb_date_time_next">n</button></div>',
		'$(".mpwpb_date_time_next").trigger("click");r.type=$("[name=mpwpb_recurring_type]").val();r.count=$("[name=mpwpb_recurring_count]").val();'
	);
	$assert(0 === ($result['ran'] ?? 1), 'recurring type: nothing runs');
	$assert('"><img src="data:," onerror="window.ran=1">' === ($result['type'] ?? '') && '3' === ($result['count'] ?? ''), 'recurring type and count are added to the form unchanged');

	// What the plugin renders itself keeps working.
	$result = $run(
		'<div class="mpwpb_style"><button id="b" data-text-change data-open-text="' . esc_attr('Add & save') . '" data-close-text="Added"><span data-text>' . esc_html('Add & save') . '</span></button><div id="n" data-text-change data-open-text="1" data-close-text="2"><span data-text>1</span></div>'
		. '<div class="mpwpb_tabs" id="g"><ul class="tabLists"><li data-tabs-target="#one">1</li><li data-tabs-target="#two">2</li></ul><div class="tabsContent"><div data-tabs="#one">1</div><div data-tabs="#two">2</div></div></div>'
		. '<select class="mpwpb_select2"><option>a</option></select>'
		. '<div id="c" data-collapse-target="p" data-collapse-close-inside="#area">c</div><div id="area"><div data-collapse="q" class="mActive">q</div></div><div data-collapse="p">p</div>'
		. '<div class="groupRadioCheck"><i data-radio-check="r"></i></div></div>'
		. '<div class="mpwpb_registration"><div class="mpwpb_date_time_area"><b data-radio-check="2030-01-02 10:00" data-date="January 2, 2030 10:00 - 10:30"></b></div><div class="mpwpb_summary_item" data-date><h6></h6></div><input type="hidden" name="mpwpb_date" value="2030-01-02 10:00"></div>',
		'r.def=$("#g li.active").attr("data-tabs-target")+"|"+$("#g [data-tabs].active").attr("data-tabs");$("#g li").eq(1).trigger("click");r.second=$("#g li.active").attr("data-tabs-target")+"|"+$("#g [data-tabs].active").attr("data-tabs");'
		. 'r.b=[];for(var i=0;i<3;i++){$("#b").trigger("click");r.b.push($("#b [data-text]").text());}$("#n").trigger("click");r.n=$("#n").text();r.s2=$(".select2-container").length;'
		. '$("#c").trigger("click");r.closed=!$("#area [data-collapse]").hasClass("mActive")&&$("[data-collapse=p]").hasClass("mActive");$("[name=mpwpb_date]").trigger("change");r.date=$(".mpwpb_summary_item h6").text();'
		. 'if(window.mpwpb_safe_url){r.url=[mpwpb_safe_url("https://example.test/a?b=1&c=2"),mpwpb_safe_url("java\tscript:x"),mpwpb_safe_url("data:text/html,x"),mpwpb_safe_url("")];}'
	);
	$assert('#one|#one' === ($result['def'] ?? ''), 'the first tab opens by default');
	$assert('#two|#two' === ($result['second'] ?? ''), 'clicking a tab opens it');
	$assert(array('Added', 'Add & save', 'Added') === ($result['b'] ?? array()), 'button labels toggle, including labels with "&"');
	$assert('2' === ($result['n'] ?? ''), 'numeric labels toggle');
	$assert(1 === ($result['s2'] ?? 0), 'select boxes still use select2');
	$assert(true === ($result['closed'] ?? false), 'opening a section closes the others in its area');
	$assert('January 2, 2030 10:00 - 10:30' === ($result['date'] ?? ''), 'the chosen time slot shows in the summary');
	$assert(array('https://example.test/a?b=1&c=2', '', '', '') === ($result['url'] ?? array()), 'data-href follows http(s) links only');
} catch (Exception $e) {
	WP_CLI::error($e->getMessage());
}
if ($failed) {
	WP_CLI::error(sprintf('%d failed, %d passed.', $failed, $checks));
}
WP_CLI::success(sprintf('%d checks passed.', $checks));
