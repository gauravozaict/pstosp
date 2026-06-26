const fs = require('fs');
const newBridge = fs.readFileSync('ict-bridge.php', 'utf8');

// Escape backslashes, backticks, and string interpolation variables for JS template literal
const escapedBridge = newBridge
  .replace(/\\/g, '\\\\')
  .replace(/`/g, '\\`')
  .replace(/\$\{/g, '\\${');

let appJsx = fs.readFileSync('admin/src/App.jsx', 'utf8');

const startStr = 'const code = `\n<?php';
const endStr = '`\n    const blob = new Blob([code]';

const startIndex = appJsx.indexOf(startStr);
if (startIndex === -1) {
    console.error("Could not find start of bridge script in App.jsx");
    process.exit(1);
}

const endIndex = appJsx.indexOf(endStr, startIndex);
if (endIndex === -1) {
    console.error("Could not find end of bridge script in App.jsx");
    process.exit(1);
}

const updatedAppJsx = appJsx.substring(0, startIndex) + 
                      'const code = `\n' + escapedBridge + 
                      appJsx.substring(endIndex);

fs.writeFileSync('admin/src/App.jsx', updatedAppJsx);
console.log("Successfully updated App.jsx with the new universal bridge script!");
