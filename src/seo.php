<?php
declare(strict_types=1);
require_once __DIR__.'/articles.php';

function seo_origin(): ?string {
    $value=rtrim(trim((string)getenv('PUBLIC_SITE_URL')),'/');
    $parts=parse_url($value);
    if (!$parts || ($parts['scheme'] ?? '')!=='https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || !empty($parts['path']) || filter_var($value,FILTER_VALIDATE_URL)===false) return null;
    return $value;
}
function seo_public_path(string $path): bool {
    // The empty blog index is reachable for visitors but is not a search
    // landing page while it has no posts; it stays out of the sitemap and is
    // marked noindex until the first article returns.
    $core=['','courses','courses/all','projects','about','contact','terms','privacy','glossary'];
    if ($path==='articles') return count(articles())>0;
    return in_array($path,$core,true)
        || (bool)preg_match('~^(course/[a-z0-9-]+|project/[0-9]+|glossary/[a-z0-9-]+)$~D',$path)
        || (str_starts_with($path,'articles/') && article_entry(substr($path,9))!==null);
}
function seo_head(string $title,string $description,bool $panel,bool $indexable): void {
    global $path;
    $gone=in_array(http_response_code(),[404,410],true);
    $indexable=$indexable && !$panel && seo_public_path($path) && !$gone;
    echo '<meta name="robots" content="'.($indexable?'index,follow':'noindex,follow').'">';
    $full=$title==='خانه' ? 'Noventix | از یادگیری تا ساختن' : $title.' | Noventix';
    $article=str_starts_with($path,'articles/') ? article_entry(substr($path,9)) : null;
    foreach (['og:title'=>$full,'og:description'=>$description,'og:type'=>($article||str_starts_with($path,'course/'))?'article':'website','og:locale'=>'fa_IR','og:site_name'=>'Noventix'] as $property=>$value) echo '<meta property="'.h($property).'" content="'.h($value).'">';
    foreach (['twitter:card'=>'summary','twitter:title'=>$full,'twitter:description'=>$description] as $name=>$value) echo '<meta name="'.h($name).'" content="'.h($value).'">';
    $origin=seo_origin();
    if ($origin && $indexable) {
        $canonical=$origin.'/'.implode('/',array_map('rawurlencode',explode('/',$path)));
        $image=$origin.'/assets/noventix-logo.webp?v=2';
        echo '<link rel="canonical" href="'.h($canonical).'">';
        echo '<meta property="og:url" content="'.h($canonical).'">';
        echo '<meta property="og:image" content="'.h($image).'">';
        echo '<meta name="twitter:image" content="'.h($image).'">';
        $data=['@context'=>'https://schema.org','@type'=>'WebPage','name'=>$title,'description'=>$description,'url'=>$canonical,'inLanguage'=>'fa-IR'];
        if (str_starts_with($path,'course/')) {
            $course=q("SELECT c.id FROM courses c WHERE c.slug=? AND c.status='published' AND EXISTS (SELECT 1 FROM lessons l WHERE l.course_id=c.id AND l.status='published')",[substr($path,7)])->fetchColumn();
            if ($course) $data['@type']='Course';
        }
        if (str_starts_with($path,'glossary/')) {
            $entry=q("SELECT term_en,term_fa,short_definition,slug FROM glossary_terms WHERE slug=? AND publication_status='published'",[substr($path,9)])->fetch();
            if ($entry) {
                $data['@type']='DefinedTerm';
                $data['name']=$entry['term_en'];
                if (trim((string)$entry['term_fa'])!=='') $data['alternateName']=$entry['term_fa'];
                $data['description']=$entry['short_definition'];
                $data['termCode']=$entry['slug'];
                $data['inDefinedTermSet']=$origin.'/glossary';
            }
        }
        if ($article) {
            echo '<meta property="article:published_time" content="'.h($article['published_at']).'">';
            $data=['@context'=>'https://schema.org','@graph'=>[
                ['@type'=>'Article','headline'=>$article['title'],'description'=>$description,'url'=>$canonical,'mainEntityOfPage'=>['@type'=>'WebPage','@id'=>$canonical],'inLanguage'=>'fa-IR','datePublished'=>$article['published_at'],'dateModified'=>$article['published_at'],'wordCount'=>$article['word_count'],'articleSection'=>$article['category'],'author'=>['@type'=>'Organization','name'=>'تحریریهٔ نوونتیکس'],'publisher'=>['@type'=>'Organization','name'=>'Noventix','url'=>$origin]],
                ['@type'=>'BreadcrumbList','itemListElement'=>[
                    ['@type'=>'ListItem','position'=>1,'name'=>'خانه','item'=>$origin.'/'],
                    ['@type'=>'ListItem','position'=>2,'name'=>'مقاله‌ها','item'=>$origin.'/articles'],
                    ['@type'=>'ListItem','position'=>3,'name'=>$article['title'],'item'=>$canonical]
                ]]
            ]];
        }
        global $seoNonce;
        $nonceAttr=!empty($seoNonce) ? ' nonce="'.h($seoNonce).'"' : '';
        echo '<script type="application/ld+json"'.$nonceAttr.'>'.json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).'</script>';
    }
}
function seo_routes(): array {
    $paths=['','courses','courses/all','projects','about','contact','terms','privacy','glossary'];
    // No articles, no blog entry: an empty listing stays out of the sitemap.
    if (count(articles())>0) {
        $paths[]='articles';
        foreach (articles() as $article) $paths[]='articles/'.$article['slug'];
    }
    foreach (published_courses() as $course) $paths[]='course/'.$course['slug'];
    foreach (array_keys(PROJECTS) as $index) $paths[]='project/'.$index;
    foreach (q("SELECT slug FROM glossary_terms WHERE publication_status='published' ORDER BY slug")->fetchAll(PDO::FETCH_COLUMN) as $slug) $paths[]='glossary/'.$slug;
    return $paths;
}
function seo_route(string $path): bool {
    if ($path==='robots.txt') {
        header('Content-Type: text/plain; charset=utf-8');
        echo "User-agent: *\nAllow: /\nDisallow: /dashboard\nDisallow: /workspace\nDisallow: /progress\nDisallow: /payment\nDisallow: /auth\nDisallow: /login\nDisallow: /verify\nDisallow: /admin-login\nDisallow: /member\n";
        if ($origin=seo_origin()) echo 'Sitemap: '.$origin."/sitemap.xml\n";
        return true;
    }
    if ($path!=='sitemap.xml') return false;
    $origin=seo_origin();
    if (!$origin) { http_response_code(503); header('Content-Type: text/plain; charset=utf-8'); echo 'نشانی نهایی سایت هنوز تنظیم نشده است.'; return true; }
    header('Content-Type: application/xml; charset=utf-8');
    echo '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
    foreach (seo_routes() as $route) echo '<url><loc>'.htmlspecialchars($origin.'/'.implode('/',array_map('rawurlencode',explode('/',$route))),ENT_XML1|ENT_QUOTES,'UTF-8').'</loc></url>';
    echo '</urlset>';
    return true;
}
