// In a CommonMark file (".md"), "<label>" or "<application>/<queue>=<seconds>" out of code are HTML
// tags: the browser gets unknown or unclosed elements, and the reader sees nothing of them. Such
// placeholders are displayed as text instead: the tags left open, or closing nothing, among the
// children of a node. Well-formed HTML is left as it is.
// MDX files (".mdx") have no HTML node: their tags are JSX, which must be valid.

const VOID_ELEMENTS = new Set(["area", "base", "br", "col", "embed", "hr", "img", "input", "link", "meta", "source", "track", "wbr"]);
// A comment, or an opening or closing tag as CommonMark defines them
const TAG = /<!--[\s\S]*?-->|<(\/?)([a-zA-Z][a-zA-Z0-9-]*)(?:\s+[a-zA-Z_:][\w.:-]*(?:\s*=\s*(?:[^\s"'=<>`]+|'[^']*'|"[^"]*"))?)*\s*(\/?)>/g;
// The nodes whose children are blocks: an HTML node among them is an HTML block, not a tag
const FLOW_PARENTS = new Set(["root", "blockquote", "listItem", "footnoteDefinition", "containerDirective"]);

export default function remarkPlaceholders() {
    return tree => displayPlaceholders(tree);
}

function displayPlaceholders(parent) {
    const open = [];
    const placeholders = new Set();

    for (const node of parent.children) {
        if (node.type !== "html") {
            if (node.children) {
                displayPlaceholders(node);
            }
            continue;
        }

        for (const [, closing, name, selfClosing] of node.value.matchAll(TAG)) {
            const element = name?.toLowerCase();
            if (!element || selfClosing || VOID_ELEMENTS.has(element)) {
                continue;
            }

            if (!closing) {
                open.push({element, node});
            } else if (open.at(-1)?.element === element) {
                open.pop();
            } else {
                placeholders.add(node);
            }
        }
    }

    open.forEach(({node}) => placeholders.add(node));

    for (const node of placeholders) {
        if (FLOW_PARENTS.has(parent.type)) {
            node.children = [{type: "text", value: node.value}];
            node.type = "paragraph";
            delete node.value;
        } else {
            node.type = "text";
        }
    }
}
