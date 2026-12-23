import assert from "node:assert/strict";
import {test} from "node:test";
import {evaluateSync} from "@mdx-js/mdx";
import {clean} from "docusaurus-plugin-openapi-docs/lib/markdown/utils.js";
import {createElement} from "react";
import {renderToStaticMarkup} from "react-dom/server";
import * as runtime from "react/jsx-runtime";
import {escapeDescription} from "./openapiMarkdown.mjs";

// The HTML of a description, written to its page by the plugin and compiled as MDX
function render(description) {
    const {default: Content} = evaluateSync(clean(escapeDescription(description)), runtime);

    return renderToStaticMarkup(createElement(Content));
}

test("a description without MDX syntax is left as it is", () => {
    assert.equal(escapeDescription("Retrieves an **asset**, see `GET /assets`."), "Retrieves an **asset**, see `GET /assets`.");
    assert.equal(escapeDescription(undefined), undefined);
});

test("a placeholder is displayed", () => {
    assert.equal(
        render('Every part PUT must send the header "Content-Type: <partContentType>", which is signed.'),
        "<p>Every part PUT must send the header &quot;Content-Type: &lt;partContentType&gt;&quot;, which is signed.</p>"
    );
    assert.equal(render("<application>/<queue>=<seconds>"), "<p>&lt;application&gt;/&lt;queue&gt;=&lt;seconds&gt;</p>");
    assert.equal(render("One of <workspace id> or <a>, when a < b"), "<p>One of &lt;workspace id&gt; or &lt;a&gt;, when a &lt; b</p>");
});

test("braces are displayed", () => {
    assert.equal(render('Returns {id, query, inversed?} or {"fr": "..."}'), "<p>Returns {id, query, inversed?} or {&quot;fr&quot;: &quot;...&quot;}</p>");
});

test("code is left as it is", () => {
    assert.equal(render("Send `<id>` and ``{a}`` then <id>"), "<p>Send <code>&lt;id&gt;</code> and <code>{a}</code> then &lt;id&gt;</p>");
    assert.equal(
        render("Example:\n\n```json\n{\"label\": \"<label>\"}\n```\n\nThen <label>."),
        "<p>Example:</p>\n<pre><code class=\"language-json\">{&quot;label&quot;: &quot;&lt;label&gt;&quot;}\n</code></pre>\n<p>Then &lt;label&gt;.</p>"
    );
});

test("valid HTML is kept", () => {
    assert.equal(
        render('A <b>bold</b> word,<br>a <a href="https://example.com">link</a> and <token>'),
        '<p>A <b>bold</b> word,<br/>a <a href="https://example.com">link</a> and &lt;token&gt;</p>'
    );
    assert.equal(
        render("<details>\n<summary>More</summary>\n\nSome *content*\n\n</details>"),
        "<details><summary>More</summary><p>Some <em>content</em></p></details>"
    );
});

test("HTML that MDX refuses is displayed as text", () => {
    assert.equal(render("<p>One<p>Two"), "<p>&lt;p&gt;One&lt;p&gt;Two</p>");
    assert.equal(render("The header X-Title: <title>"), "<p>The header X-Title: &lt;title&gt;</p>");
    assert.equal(render("<b>Open\n\nclosed in another paragraph</b>"), "<p>&lt;b&gt;Open</p>\n<p>closed in another paragraph&lt;/b&gt;</p>");
    assert.equal(render('<span style="color: red">red</span>'), "<p>&lt;span style=&quot;color: red&quot;&gt;red&lt;/span&gt;</p>");
});

test("a line starting with import or export is displayed", () => {
    assert.equal(render("export of the assets\n\nimport them back"), "<p>export of the assets</p>\n<p>import them back</p>");
});
