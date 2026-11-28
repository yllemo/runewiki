const fs=require('fs');
const css=fs.readFileSync('templates/default/assets/css/style.css','utf8');
const dark=css.match(/\[data-theme="dark"\] \{([\s\S]*?)\n\}/)[1];
const colors=Object.fromEntries([...dark.matchAll(/--([\w-]+):\s*(#[\da-f]{6})/gi)].map(m=>[m[1],m[2]]));
function lum(hex){const c=hex.slice(1).match(/../g).map(x=>parseInt(x,16)/255).map(v=>v<=.04045?v/12.92:((v+.055)/1.055)**2.4);return c[0]*.2126+c[1]*.7152+c[2]*.0722;}
function ratio(a,b){const x=lum(a),y=lum(b);return(Math.max(x,y)+.05)/(Math.min(x,y)+.05);}
let minimum=100,count=0;
for(const bg of ['bg-color','bg-card','bg-subtle'])for(const fg of ['text-color','text-secondary','link-color','link-hover','accent','gs-red','gs-green','gs-orange']){const r=ratio(colors[fg],colors[bg]);if(r<4.5)throw Error(fg+' on '+bg+': '+r);minimum=Math.min(minimum,r);count++;}
for(const bg of ['accent','accent-hover','gs-red']){if(ratio(colors['on-accent'],colors[bg])<4.5)throw Error('Filled button contrast');}
for(const bg of ['bg-color','bg-card','bg-subtle']){if(ratio(colors['control-border'],colors[bg])<3)throw Error('Control border contrast');}
console.log('PASS '+count+' text pairs, filled buttons and control borders. Lowest text ratio '+minimum.toFixed(2)+':1');

if(colors['gs-navbar-blue']!=='#006298')throw Error('Navbar must match light theme');
if(ratio('#FFFFFF',colors['gs-navbar-blue'])<4.5)throw Error('Navbar text contrast');
console.log('PASS shared blue navbar and white navigation text contrast');
