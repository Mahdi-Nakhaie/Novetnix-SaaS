import{g as N,a as A,r as U,f as S,af as D,j as g,h as E,i as x,k as X,l as m,m as c,L as u,aS as $,O as p,aT as j,aU as R}from"./ws-BLU-nEw5.js";function K(a){return N("MuiLinearProgress",a)}A("MuiLinearProgress",["root","colorPrimary","colorSecondary","determinate","indeterminate","buffer","query","dashed","bar","bar1","bar2"]);const C=4,w={},k=R`
  0% {
    left: -35%;
    right: 100%;
  }

  60% {
    left: 100%;
    right: -90%;
  }

  100% {
    left: 100%;
    right: -90%;
  }
`,Y=typeof k!="string"?j`
        animation: ${k} 2.1s cubic-bezier(0.65, 0.815, 0.735, 0.395) infinite;
      `:null,L=R`
  0% {
    left: -200%;
    right: 100%;
  }

  60% {
    left: 107%;
    right: -8%;
  }

  100% {
    left: 107%;
    right: -8%;
  }
`,_=typeof L!="string"?j`
        animation: ${L} 2.1s cubic-bezier(0.165, 0.84, 0.44, 1) 1.15s infinite;
      `:null,h=R`
  0% {
    opacity: 1;
    background-position: 0 -23px;
  }

  60% {
    opacity: 0;
    background-position: 0 -23px;
  }

  100% {
    opacity: 1;
    background-position: -200px -23px;
  }
`,F=typeof h!="string"?j`
        animation: ${h} 3s infinite linear;
      `:null,V=a=>{const{classes:t,variant:r,color:i}=a,y={root:["root",`color${x(i)}`,r],dashed:["dashed"],bar1:["bar","bar1"],bar2:["bar","bar2",r==="buffer"&&`color${x(i)}`]};return X(y,K,t)},M=(a,t)=>a.vars?a.vars.palette.LinearProgress[`${t}Bg`]:a.palette.mode==="light"?a.lighten(a.palette[t].main,.62):a.darken(a.palette[t].main,.5),G=m("span",{name:"MuiLinearProgress",slot:"Root",overridesResolver:(a,t)=>{const{ownerState:r}=a;return[t.root,t[`color${x(r.color)}`],t[r.variant]]}})(c(({theme:a})=>({position:"relative",overflow:"hidden",display:"block",height:4,zIndex:0,"@media print":{colorAdjust:"exact"},variants:[...Object.entries(a.palette).filter(u()).map(([t])=>({props:{color:t},style:{backgroundColor:M(a,t)}})),{props:({ownerState:t})=>t.color==="inherit"&&t.variant!=="buffer",style:{"&::before":{content:'""',position:"absolute",left:0,top:0,right:0,bottom:0,backgroundColor:"currentColor",opacity:.3}}},{props:{variant:"buffer"},style:{backgroundColor:"transparent"}},{props:{variant:"query"},style:{transform:"rotate(180deg)"}}]}))),H=m("span",{name:"MuiLinearProgress",slot:"Dashed"})(c(({theme:a})=>({position:"absolute",marginTop:0,height:"100%",width:"100%",backgroundSize:"10px 10px",backgroundPosition:"0 -23px",variants:[{props:{color:"inherit"},style:{opacity:.3,backgroundImage:"radial-gradient(currentColor 0%, currentColor 16%, transparent 42%)"}},...Object.entries(a.palette).filter(u()).map(([t])=>{const r=M(a,t);return{props:{color:t},style:{backgroundImage:`radial-gradient(${r} 0%, ${r} 16%, transparent 42%)`}}})]})),F||{animation:`${h} 3s infinite linear`},c(({theme:a})=>$(a,{animation:"none"})||w)),J=m("span",{name:"MuiLinearProgress",slot:"Bar1",overridesResolver:(a,t)=>[t.bar,t.bar1]})(c(({theme:a})=>{const t=$(a,{animation:"none",left:"30%",right:"auto",width:"40%"});return{width:"100%",position:"absolute",left:0,bottom:0,top:0,...p(a,"transform",{duration:"0.2s",easing:"linear"}),transformOrigin:"left",variants:[{props:{color:"inherit"},style:{backgroundColor:"currentColor"}},...Object.entries(a.palette).filter(u()).map(([r])=>({props:{color:r},style:{backgroundColor:(a.vars||a).palette[r].main}})),{props:{variant:"determinate"},style:{...p(a,"transform",{duration:`.${C}s`,easing:"linear"})}},{props:{variant:"buffer"},style:{zIndex:1,...p(a,"transform",{duration:`.${C}s`,easing:"linear"})}},{props:({ownerState:r})=>r.variant==="indeterminate"||r.variant==="query",style:{width:"auto"}},{props:({ownerState:r})=>r.variant==="indeterminate"||r.variant==="query",style:Y||{animation:`${k} 2.1s cubic-bezier(0.65, 0.815, 0.735, 0.395) infinite`}},...t?[{props:({ownerState:r})=>r.variant==="indeterminate"||r.variant==="query",style:t}]:[]]}})),Q=m("span",{name:"MuiLinearProgress",slot:"Bar2",overridesResolver:(a,t)=>[t.bar,t.bar2]})(c(({theme:a})=>{const t=$(a,{animation:"none",display:"none"});return{width:"100%",position:"absolute",left:0,bottom:0,top:0,...p(a,"transform",{duration:"0.2s",easing:"linear"}),transformOrigin:"left",variants:[...Object.entries(a.palette).filter(u()).map(([r])=>({props:{color:r},style:{"--LinearProgressBar2-barColor":(a.vars||a).palette[r].main}})),{props:({ownerState:r})=>r.variant!=="buffer"&&r.color!=="inherit",style:{backgroundColor:"var(--LinearProgressBar2-barColor, currentColor)"}},{props:({ownerState:r})=>r.variant!=="buffer"&&r.color==="inherit",style:{backgroundColor:"currentColor"}},{props:{color:"inherit"},style:{opacity:.3}},...Object.entries(a.palette).filter(u()).map(([r])=>({props:{color:r,variant:"buffer"},style:{backgroundColor:M(a,r),...p(a,"transform",{duration:`.${C}s`,easing:"linear"})}})),{props:({ownerState:r})=>r.variant==="indeterminate"||r.variant==="query",style:{width:"auto"}},{props:({ownerState:r})=>r.variant==="indeterminate"||r.variant==="query",style:_||{animation:`${L} 2.1s cubic-bezier(0.165, 0.84, 0.44, 1) 1.15s infinite`}},...t?[{props:({ownerState:r})=>r.variant==="indeterminate"||r.variant==="query",style:t}]:[]]}})),Z=U.forwardRef(function(t,r){const i=S({props:t,name:"MuiLinearProgress"}),{className:y,color:T="primary",max:q,min:z,value:v,valueBuffer:O,variant:n="indeterminate",...B}=i,o={...i,color:T,variant:n},s=z??0,P=q??100,f=V(o),I=D(),d={},b={bar1:{},bar2:{}};if((n==="determinate"||n==="buffer")&&v!==void 0){const l=P-s;let e=(v-s)/l*100-100;I&&(e=-e),b.bar1.transform=l>0?`translateX(${e}%)`:"translateX(-100%)",d["aria-valuenow"]=v,d["aria-valuemin"]=s,d["aria-valuemax"]=P}if(n==="buffer"&&O!==void 0){const l=P-s;let e=(O-s)/l*100-100;I&&(e=-e),b.bar2.transform=l>0?`translateX(${e}%)`:"translateX(-100%)"}return g.jsxs(G,{className:E(f.root,y),ownerState:o,role:"progressbar",...d,ref:r,...B,children:[n==="buffer"?g.jsx(H,{className:f.dashed,ownerState:o}):null,g.jsx(J,{className:f.bar1,ownerState:o,style:b.bar1}),n==="determinate"?null:g.jsx(Q,{className:f.bar2,ownerState:o,style:b.bar2})]})});export{Z as L};
