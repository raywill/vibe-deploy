<?php
declare(strict_types=1);
function head(string $title,string $section=''): void {
    echo '<!doctype html><html lang="zh-CN"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.esc($title).' · Vibe Deploy</title><link rel="stylesheet" href="assets/style.css"><script defer src="assets/ui.js"></script><body><header class="top"><div class="top-inner"><span class="brand"><b aria-hidden="true">◆</b> Vibe Deploy</span><span class="section">'.esc($section).'</span></div></header><main>';
}
function foot(): void { echo '</main></body></html>'; }
function alertBox(string $msg,bool $error=true): void {
    if ($msg!=='') echo '<div class="notice '.($error?'error':'good').'" role="'.($error?'alert':'status').'">'.esc($msg).'</div>';
}
function field(string $label,string $name,string $value='',string $type='text',string $extra=''): void {
    echo '<label><span>'.esc($label).'</span><input name="'.esc($name).'" type="'.esc($type).'" value="'.esc($value).'" required '.$extra.'></label>';
}
function codeBox(string $label,string $text): void {
    echo '<div class="copy"><label><span>'.esc($label).'</span><textarea readonly spellcheck="false" rows="6">'.esc($text).'</textarea></label><button type="button" class="soft copy-button">复制</button></div>';
}
function fmtDate(int $time): string { return gmdate('Y-m-d H:i',$time).' UTC'; }
