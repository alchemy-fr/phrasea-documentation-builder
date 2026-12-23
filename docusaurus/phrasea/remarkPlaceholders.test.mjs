import assert from "node:assert/strict";
import {test} from "node:test";
import {compileSync} from "@mdx-js/mdx";
import remarkPlaceholders from "./remarkPlaceholders.mjs";

// The texts of a CommonMark source once the plugin is applied, its HTML nodes between ⟦ and ⟧
function read(source) {
    const parts = [];
    const collect = node => {
        if (node.type === "html") {
            parts.push(`⟦${node.value}⟧`);
            // No HTML parser here
            node.type = "text";
        } else if (node.type === "text" || node.type === "inlineCode" || node.type === "code") {
            parts.push(node.value);
        }
        node.children?.forEach(collect);
    };
    compileSync(source, {format: "md", remarkPlugins: [remarkPlaceholders, () => collect]});

    return parts.join("");
}

test("placeholders are displayed as text", () => {
    assert.equal(read('*"Reference image N: <label>"*'), '"Reference image N: <label>"');
    assert.equal(
        read('entries separated by spaces, "<application>/<queue>=<seconds>", "<application>/*=<seconds>" for the others'),
        'entries separated by spaces, "<application>/<queue>=<seconds>", "<application>/*=<seconds>" for the others'
    );
    assert.equal(read("Set <Your API key> and {braces}"), "Set <Your API key> and {braces}");
    assert.equal(read("- item\n\n  <workspace id>\n"), "item<workspace id>");
    assert.equal(read("an unexpected </b> closing tag"), "an unexpected </b> closing tag");
});

test("well-formed HTML is left as it is", () => {
    assert.equal(
        read('A <b>bold</b> word,<br>an <img src="a.png"> and <!-- a comment --> a <a href="https://example.com">link</a>'),
        'A ⟦<b>⟧bold⟦</b>⟧ word,⟦<br>⟧an ⟦<img src="a.png">⟧ and ⟦<!-- a comment -->⟧ a ⟦<a href="https://example.com">⟧link⟦</a>⟧'
    );
    assert.equal(
        read("<details>\n<summary>More</summary>\n\nSome *content* with <id>\n\n</details>"),
        "⟦<details>\n<summary>More</summary>⟧Some content with <id>⟦</details>⟧"
    );
});

test("code is left as it is", () => {
    assert.equal(read("Send `<id>` then:\n\n```\n<label>\n```\n"), "Send <id> then:<label>");
});
