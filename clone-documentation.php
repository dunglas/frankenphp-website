<?php

// Regex for performing transformations
const LINK_PATTERN = '\[([^\]]+)\]\(([^)]+)\)';
const LINKS_REGEX = '/' . LINK_PATTERN . '/';

function markdownToYaml($markdownText)
{
    $links = [];
    preg_match_all(LINKS_REGEX, $markdownText, $matches, PREG_SET_ORDER);
    foreach ($matches as $match) {
        $title = str_replace('**', '', $match[1]);
        $url = $match[2];
        $links[] = ["title" => $title, "url" => $url];
    }
    $yamlOutput = "links:\n";
    foreach ($links as $link) {
        $yamlOutput .= "  - title: {$link['title']}\n    url: {$link['url']}\n";
    }
    return $yamlOutput;
}

// Function to delete a directory and its contents
// Function to delete a directory and its contents
function deleteDirectory($dir)
{
    if (is_link($dir) || !is_dir($dir)) {
        return unlink($dir);
    }

    if (!file_exists($dir)) {
        return true;
    }

    foreach (scandir($dir) as $item) {
        if ($item == '.' || $item == '..') {
            continue;
        }
        if (!deleteDirectory($dir . DIRECTORY_SEPARATOR . $item)) {
            return false;
        }
    }

    return rmdir($dir);
}


// Function to delete ".md" at the end of the links and add /docs prefix when necessary
function fixLinks($content, $lang = "en")
{
    // Match code first: Go generics like Type[any](args) look like Markdown links
    $pattern = '/(```.*?```|`[^`\n]+`)|' . LINK_PATTERN . '/s';

    $content = preg_replace_callback($pattern, function ($matches) {
        // matched code, leave as-is
        if (!empty($matches[1])) {
            return $matches[1];
        }

        $textLink = $matches[2];
        $url = $matches[3];

        // Handle image links (png, svg, jpg) that are not absolute
        if (!preg_match('/^http/', $url) && preg_match('/\.(png|svg|jpg)$/', $url)) {
            $imageName = basename($url);
            return "[$textLink](https://raw.githubusercontent.com/dunglas/frankenphp/main/docs/$imageName)";
        }

        // Handle anchor links directly (e.g. "#section")
        if (strpos($url, '#') === 0) {
            return "[$textLink]($url)";
        }

        // SECURITY.md has no page on the website
        if (preg_match('#^(\.\./)+SECURITY\.md$#', $url)) {
            return "[$textLink](https://github.com/php/frankenphp/blob/main/SECURITY.md)";
        }

        // Normalize URL
        if (preg_match('/^docs/', $url) || !preg_match('/^http/', $url)) {
            [$url, $fragment] = array_pad(explode('#', $url, 2), 2, null);
            $url = preg_replace('/^docs/', '/docs', $url); // Ensure leading /docs
            $url = str_replace('.md', '', $url); // Remove .md extension
            $url = strpos($url, '/') === 0 ? "/docs$url" : "/docs/$url"; // Ensure correct path
            $url = str_replace('docs/CONTRIBUTING', 'docs/contributing', $url); // Specific case
            // Add trailing slash if it's not a file
            if (!str_ends_with($url, '/') && !str_contains($url, '.')) {
                $url .= '/';
            }
            if ($fragment !== null) {
                $url .= "#$fragment";
            }
        }
        // Remove base domain if present
        $url = preg_replace('#^https://frankenphp.dev#', '', $url);

        return "[$textLink]($url)";
    }, $content);


    // Add language prefix for non-English docs
    if ($lang !== "en") {
        $content = preg_replace_callback(
            "/(?<=^|[^a-zA-Z0-9])\/docs\/(?!$lang)([^\/]+)\/?/",
            function ($matches) use ($lang) {
                return "/$lang/docs/{$matches[1]}/"; // Adjust path with language
            },
            $content
        );
    }

    // Clean up unwanted patterns
    $content = preg_replace('#/docs/docs(/|$)#', '/docs$1', $content);
    $content = preg_replace('#/docs/(?:\.\.|README)/\##', '/docs/#', $content);

    return $content;
}

// Function to add layout and title on docs pages.
// Detects existing upstream YAML frontmatter (title, description) so the
// SEO-tuned values added in php/frankenphp#2394 are preserved.
function addFrontmatter($content)
{
    $upstreamTitle = "";
    $upstreamDescription = "";

    if (preg_match('/^---\s*\R(.*?)\R---\s*\R(.*)$/s', $content, $m)) {
        $upstream = $m[1];
        $content = $m[2];
        if (preg_match('/^title:\s*(.+?)\s*$/m', $upstream, $tm)) {
            $upstreamTitle = trim($tm[1], "\"'");
        }
        if (preg_match('/^description:\s*(.+?)\s*$/m', $upstream, $dm)) {
            $upstreamDescription = trim($dm[1], "\"'");
        }
    }

    $navtitle = "";
    $title = "FrankenPHP";
    if (preg_match('/#\s+([^\n]+)/', $content, $matches)) {
        $navtitle = $matches[1];
        $title = stripos($navtitle, 'frankenphp') === 0
            ? $navtitle
            : "FrankenPHP | $navtitle";
    }

    $escape = fn ($s) => str_replace('"', '\\"', $s);

    $frontmatter = "---\nlayout: docs\ntitle: \"" . $escape($title) . "\"\nnav: \"" . $escape($navtitle) . "\"\n";
    if ($upstreamTitle !== "") {
        $frontmatter .= "seotitle: \"" . $escape($upstreamTitle) . "\"\n";
    }
    if ($upstreamDescription !== "") {
        $frontmatter .= "description: \"" . $escape($upstreamDescription) . "\"\n";
    }
    $frontmatter .= "---\n";

    return $frontmatter . $content;
}

function generateLangDocumentation($repoURL, $lang = "en")
{
    // Special case: "cn" should become "zh" in destination
    $langDest = ($lang === "cn") ? "zh" : $lang;

    $DOCS_TO_CLONE = $lang === "en" ? "docs" : "docs/$lang";
    $DESTINATION_DIRECTORY = __DIR__ . "/content/$langDest";
    $DOCS_DESTINATION = "$DESTINATION_DIRECTORY/docs";
    $NAV_DESTINATION = __DIR__ . "/data/$langDest/nav.yaml";
    $TEMP_DIR = __DIR__ . "/temp-documentation";

    // Reset temp directory
    if (file_exists($TEMP_DIR) && !deleteDirectory($TEMP_DIR)) {
        echo "Error deleting temporary directory\n";
        return;
    }

    // Clone repository
    exec("git clone $repoURL $TEMP_DIR", $output, $returnCode);
    if ($returnCode !== 0) {
        echo "Error cloning repository\n";
        return;
    }

    // Reset docs destination
    if (file_exists($DOCS_DESTINATION) && !deleteDirectory($DOCS_DESTINATION)) {
        echo "Error deleting docs destination\n";
        return;
    }

    mkdir($DOCS_DESTINATION, 0755, true);

    // Copy only .md files from docs
    foreach (scandir("$TEMP_DIR/$DOCS_TO_CLONE") as $file) {
        if (str_ends_with($file, ".md")) {
            copy("$TEMP_DIR/$DOCS_TO_CLONE/$file", "$DOCS_DESTINATION/$file");
        }
    }

    // Handle CONTRIBUTING.md
    $CONTRIBUTING_SOURCE = $TEMP_DIR . ($lang === "en" ? "" : "/docs/$lang") . "/CONTRIBUTING.md";
    if (is_file($CONTRIBUTING_SOURCE)) {
        if (!copy($CONTRIBUTING_SOURCE, $DOCS_DESTINATION . "/contributing.md")) {
            echo "Error when copying CONTRIBUTING.md\n";
            return;
        }
        rename(
            $DOCS_DESTINATION . "/CONTRIBUTING.md",
            $DOCS_DESTINATION . "/contributing.md"
        );
    }

    // handle install.sh (only for English docs)
    if ($lang === "en") {
        $INSTALLSH = "$TEMP_DIR/install.sh";
        $DEST = __DIR__ . "/static/install.sh";

        if (is_file($INSTALLSH)) {
            if (!copy($INSTALLSH, $DEST)) {
                echo "Error when copying install.sh\n";
                return;
            }
        }

        $INSTALLPS1 = "$TEMP_DIR/install.ps1";
        $DEST = __DIR__ . "/static/install.ps1";

        if (is_file($INSTALLPS1)) {
            if (!copy($INSTALLPS1, $DEST)) {
                echo "Error when copying install.ps1\n";
                return;
            }
        }

        $LLMSTXT = "$TEMP_DIR/llms.txt";
        $DEST = __DIR__ . "/static/llms.txt";

        if (is_file($LLMSTXT)) {
            if (!copy($LLMSTXT, $DEST)) {
                echo "Error when copying llms.txt\n";
                return;
            }
        }
    }


    /* handle index / README file */
    $README_SOURCE = $TEMP_DIR . ($lang === "en" ? "" : "/docs/$lang") . "/README.md";
    if (!is_file($README_SOURCE)) {
        $README_SOURCE = "$TEMP_DIR/README.md";
    }

    if (is_file($README_SOURCE)) {
        $content = file_get_contents($README_SOURCE);

        // fix image links
        $content = preg_replace_callback(
            '/src="((?!http)[^"]*)"/',
            function ($matches) {
                $cleanPath = str_replace('../../', '', $matches[1]);
                return 'src="https://raw.githubusercontent.com/dunglas/frankenphp/main/' . $cleanPath . '"';
            },
            $content
        );

        file_put_contents("$DOCS_DESTINATION/_index.md", $content);
    }

    // remove leftover README.md if any
    $readmeInDest = "$DOCS_DESTINATION/README.md";
    if (is_file($readmeInDest)) {
        unlink($readmeInDest);
    }

    // Modify .md files in the docs directory
    foreach (scandir($DOCS_DESTINATION) as $file) {
        if (pathinfo($file, PATHINFO_EXTENSION) !== "md") {
            continue;
        }

        $filePath = "$DOCS_DESTINATION/$file";
        $content = file_get_contents($filePath);
        $content = addFrontmatter($content);
        $content = fixLinks($content, $langDest);
        file_put_contents($filePath, $content);
    }

    // reload updated _index.md
    $content = file_get_contents("$DOCS_DESTINATION/_index.md");

    // Extract content between the 2nd and 3rd "##" headings
    preg_match_all('/^##\s.*/m', $content, $matches, PREG_OFFSET_CAPTURE);

    if (count($matches[0]) >= 2) {
        $start = $matches[0][1][1] + strlen($matches[0][1][0]);
        $end = $matches[0][2][1] ?? strlen($content);

        $navContent = substr($content, $start, $end - $start);

        $yamlOutput = markdownToYaml($navContent);
        file_put_contents($NAV_DESTINATION, $yamlOutput);
    } else {
        echo "Not enough sections found.";
    }

    // Clean up
    if (!deleteDirectory($TEMP_DIR)) {
        echo "Error when deleting the temporary directory\n";
    }
}

$githubKey = $_SERVER["GITHUB_KEY"] ?? false;

if (!$githubKey) {
    echo "The GITHUB_KEY environment variable is not defined." . PHP_EOL;
    $githubKey = "XXX";
}


$repoURL = "https://$githubKey@github.com/php/frankenphp.git";

const languages = ["en", "cn", "es", "fr", "tr", "ru", "ja", "pt-br", "it", "vi"];

foreach (languages as $l) {
    generateLangDocumentation($repoURL, $l);
}
