const fs = require('node:fs');
const path = require('node:path');
const postcss = require('postcss');

const root = path.resolve(process.argv[2]);
const cssPath = path.join(root, 'public', 'css', 'filament', 'filament', 'app.css');
const source = fs.readFileSync(cssPath, 'utf8');
const parsed = postcss.parse(source, { from: cssPath });
const maxBytes = 300 * 1024;

function splitLargeNode(node) {
  if (Buffer.byteLength(node.toString()) <= maxBytes) return [node];
  if (node.type === 'atrule' && node.nodes && !['keyframes', '-webkit-keyframes'].includes(node.name.toLowerCase())) {
    const groups = [];
    let current = [];
    let currentBytes = 0;
    for (const child of node.nodes) {
      for (const smaller of splitLargeNode(child)) {
        const size = Buffer.byteLength(smaller.toString());
        if (current.length && currentBytes + size > maxBytes) {
          groups.push(current);
          current = [];
          currentBytes = 0;
        }
        current.push(smaller);
        currentBytes += size;
      }
    }
    if (current.length) groups.push(current);
    return groups.map((children) => node.clone({ nodes: children }));
  }
  return [node];
}

const fragments = parsed.nodes
  .filter((node) => !(node.type === 'atrule' && node.name.toLowerCase() === 'charset'))
  .flatMap(splitLargeNode);
const parts = [];
let nodes = [];
let bytes = 0;
for (const node of fragments) {
  const size = Buffer.byteLength(node.toString());
  if (nodes.length && bytes + size > maxBytes) {
    parts.push(nodes);
    nodes = [];
    bytes = 0;
  }
  nodes.push(node);
  bytes += size;
}
if (nodes.length) parts.push(nodes);

const filenames = parts.map((part, index) => {
  const name = `app-part-${String(index + 1).padStart(2, '0')}.css`;
  const content = postcss.root({ nodes: part }).toString();
  fs.writeFileSync(path.join(path.dirname(cssPath), name), content);
  if (Buffer.byteLength(content) >= 500 * 1024) throw new Error(`${name} exceeds the upload file limit`);
  return name;
});

fs.writeFileSync(cssPath, filenames.map((name) => `@import "./${name}";`).join('\n') + '\n');
process.stdout.write(JSON.stringify({ originalBytes: Buffer.byteLength(source), parts: filenames }, null, 2));
