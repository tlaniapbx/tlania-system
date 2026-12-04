<link rel="stylesheet" media="screen" type="text/css" href="modules/{$module_name}/applets/News/tpl/css/styles.css" />
{foreach from=$NEWS_LIST item=NEWS_ITEM}
<div class="neo-applet-news-row">
    <span class="neo-applet-news-row-date">{$NEWS_ITEM.date_format}</span>
    <a href="https://twitter.com/share?original_referer={$WEBSITE|escape:"url"}&related=&source=tweetbutton&text={$NEWS_ITEM.title|escape:"url"}&url={$NEWS_ITEM.link|escape:"url"}&via=tlaniaGui"  target="_blank">
        <i class="fa fa-twitter" style="color:#4099FF;"></i>
    </a>
    <a href="{$NEWS_ITEM.link}" target="_blank">{$NEWS_ITEM.title|escape:"html"}</a>
</div>
{foreachelse}
<div class="neo-applet-news-row">{if !empty($NEWS_LINK)}<a href="{$NEWS_LINK|escape:"html"}" target="_blank" rel="noopener">{$NO_NEWS}</a>{else}{$NO_NEWS}{/if}</div>
{/foreach}
