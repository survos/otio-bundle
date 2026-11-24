/** OTIO playback composition (Remotion). The browser player and the MP4 renderer both mount this. */
import {fadeLevel} from './fade';
import {subtitleAt, subtitleChunks} from './subtitles';
import React from 'react';
import {AbsoluteFill, Easing, Img, Sequence, interpolate, Html5Audio as Audio, Html5Video as Video, useCurrentFrame} from 'remotion';

export type PlaybackClip = {
  id: string; assetId: string; name: string; kind: 'image' | 'audio' | 'video'; url: string;
  startFrame: number; durationFrames: number; sourceStartSeconds: number; layer: number;
  gain: number; muted: boolean; layout: 'editorial' | 'lower-third' | 'title' | 'credits' | 'chat'; caption: string; eyebrow: string; credit: string;
  chat?: {previous?: {speaker: string; text: string}; outgoing?: boolean; time?: string};
  fadeInFrames?: number; fadeOutFrames?: number;
  motion: {fromScale: number; toScale: number; fromX: number; toX: number; fromY: number; toY: number};
};
export type Playback = {version: number; title: string; fps: number; width: number; height: number; durationFrames: number; fadeInFrames?: number; fadeOutFrames?: number; clips: PlaybackClip[]};
export type CompositionProps = {projection: Playback; motion: boolean; captions: boolean};

const EASE = Easing.bezier(0.65, 0, 0.35, 1);
/** 0→1→0 envelope: in over [start, start+len], out over [end-len, end] (frames, clip-relative). */
function wipe(frame: number, start: number, end: number, len = 20): number {
  if (end - start <= 2 * len) return frame >= start && frame < end ? 1 : 0;
  return interpolate(frame, [start, start + len, end - len, end], [0, 1, 1, 0], {extrapolateLeft: 'clamp', extrapolateRight: 'clamp', easing: EASE});
}
/** A left-to-right crop reveal, the way broadcast lower thirds wipe on and off. */
const reveal = (amount: number): React.CSSProperties => ({clipPath: `inset(0 ${(1 - amount) * 100}% 0 0)`});

function Visual({clip, fps, motion, captions, level}: {clip: PlaybackClip; fps: number; motion: boolean; captions: boolean; level: number}) {
  const frame = useCurrentFrame();
  const progress = Math.min(1, Math.max(0, frame / Math.max(1, clip.durationFrames - 1)));
  const scale = motion ? interpolate(progress, [0, 1], [clip.motion.fromScale, clip.motion.toScale]) : 1;
  const x = motion ? interpolate(progress, [0, 1], [clip.motion.fromX, clip.motion.toX]) : 50;
  const y = motion ? interpolate(progress, [0, 1], [clip.motion.fromY, clip.motion.toY]) : 50;
  // Clip-relative fades: an upper layer fading in over the clip below reads as a crossfade.
  const opacity = fadeLevel(frame, clip.durationFrames, clip.fadeInFrames ?? 0, clip.fadeOutFrames ?? 0);
  const lower = clip.layout === 'lower-third';
  const title = clip.layout === 'title';
  const credits = clip.layout === 'credits';
  // A lower third identifies the scene, then gets out of the way (about five seconds).
  const lowerHold = Math.min(clip.durationFrames, Math.round(fps * 5.5));
  const lowerIn = (delay: number) => wipe(frame, 8 + delay, lowerHold - delay);
  const lowerOn = lower && frame < lowerHold;
  // Title card: each element rises in after `seconds`; all clear 1.6s before the clip ends. A card shorter than
  // five seconds (a trailer card) runs the same choreography proportionally faster, so it is still seen.
  const pace = Math.min(1, clip.durationFrames / (5 * fps));
  const titleIn = (seconds: number) => wipe(frame, Math.round(seconds * fps * pace), clip.durationFrames - Math.round(1.6 * fps * pace), Math.max(1, Math.round(0.7 * fps * pace)));
  const imageStyle: React.CSSProperties = {width: '100%', height: '100%', objectFit: 'cover', objectPosition: `${x}% ${y}%`, transform: `scale(${scale})`, transformOrigin: `${x}% ${y}%`};
  if (clip.layout === 'chat') {
    const outgoing=clip.chat?.outgoing ?? false;
    const previous=clip.chat?.previous;
    const enter=interpolate(frame,[0,12],[0,1],{extrapolateLeft:'clamp',extrapolateRight:'clamp'});
    const senderColor=clip.name.startsWith('Elizabeth')?'#cf286b':'#a36a20';
    return <AbsoluteFill style={{background:'#142e2d',alignItems:'center',justifyContent:'center',fontFamily:'Arial, sans-serif'}}>
      <div data-otio-chat style={{width:1120,height:650,borderRadius:22,overflow:'hidden',boxShadow:'0 18px 65px #0008',border:'2px solid #47706b',display:'flex',flexDirection:'column'}}>
        <div style={{height:88,flexShrink:0,background:'#075e54',color:'white',display:'flex',alignItems:'center',padding:'0 28px',gap:18}}>
          <div style={{width:52,height:52,borderRadius:'50%',background:'#d0e7d3',color:'#075e54',display:'grid',placeItems:'center',fontSize:28,fontWeight:700}}>S</div>
          <div><div style={{fontSize:29,fontWeight:600}}>Sibs</div><div style={{fontSize:16,opacity:.8,marginTop:6}}>Elizabeth, Kathleen, Michael · Family group</div></div>
          <div style={{marginLeft:'auto',fontSize:19,opacity:.85}}>WhatsApp</div><div style={{fontSize:30,marginLeft:18}}>⋮</div>
        </div>
        <div style={{flex:1,position:'relative',overflow:'hidden',backgroundColor:'#eee8df',backgroundImage:'radial-gradient(#b7b4a433 1.5px, transparent 1.5px)',backgroundSize:'22px 22px',padding:'18px 38px',display:'flex',flexDirection:'column',gap:15}}>
          <div style={{alignSelf:'center',background:'#fff9',color:'#53615c',borderRadius:8,padding:'7px 16px',fontSize:15}}>The conversation that inspired the film</div>
          {previous && <div style={{alignSelf:'flex-start',maxWidth:840,background:'#fffffff0',padding:'12px 20px',borderRadius:'0 13px 13px 13px',boxShadow:'0 1px 2px #0002',fontSize:20,color:'#59615c'}}>
            <div style={{fontSize:17,fontWeight:700,color:previous.speaker.startsWith('Elizabeth')?'#cf286b':'#a36a20',marginBottom:7}}>{previous.speaker}</div>
            {previous.text.length>135?previous.text.slice(0,132)+'…':previous.text}
          </div>}
          <div style={{alignSelf:outgoing?'flex-end':'flex-start',maxWidth:850,background:outgoing?'#d9fdd3':'#fff',padding:'18px 24px 12px',borderRadius:outgoing?'15px 0 15px 15px':'0 15px 15px 15px',boxShadow:'0 2px 3px #0002',opacity:enter,transform:`translateY(${(1-enter)*12}px)`}}>
            {!outgoing && <div style={{fontSize:22,fontWeight:700,color:senderColor,marginBottom:12}}>{clip.name}</div>}
            <div style={{fontSize:27,lineHeight:1.38,color:'#15211c'}}>{clip.caption}</div>
            <div style={{fontSize:15,textAlign:'right',color:'#7b837c',marginTop:9}}>{clip.chat?.time ?? ''}{outgoing && <span style={{color:'#53bdeb',marginLeft:10}}>✓✓</span>}</div>
          </div>
        </div>
        <div style={{height:65,flexShrink:0,background:'#f0f2f5',display:'flex',alignItems:'center',gap:18,padding:'0 24px',color:'#69767b',fontSize:25}}>
          <span>＋</span><div style={{background:'white',borderRadius:10,flex:1,padding:'12px 20px',fontSize:19,color:'#9ba4a8'}}>Message</div><span style={{fontSize:22}}>◉</span>
        </div>
      </div>
    </AbsoluteFill>;
  }
  return <AbsoluteFill style={{background: 'transparent', opacity, overflow: 'hidden'}}>
    {clip.kind === 'image'
      ? <Img src={clip.url} style={imageStyle} data-otio-visual={clip.id}/>
      : <Video src={clip.url} preload="metadata" trimBefore={Math.round(clip.sourceStartSeconds * fps)} muted={clip.muted} volume={clip.gain * level} style={imageStyle}/>}
    {credits ? <>
    <AbsoluteFill style={{background:'rgba(4,9,15,.86)', pointerEvents:'none'}}/>
    <div data-otio-credits style={{position:'absolute',left:0,right:0,top:`${(1-progress)*100}%`,transform:`translateY(-${progress*100}%)`,textAlign:'center',color:'#fffaf1'}}>
      <div style={{fontSize:16,letterSpacing:4,textTransform:'uppercase',color:'#d9b071'}}>{clip.eyebrow}</div>
      <div style={{fontFamily:'Georgia, serif',fontSize:56,margin:'14px 0 60px'}}>{clip.name}</div>
      {clip.caption.split(/\n\s*\n/).map((section, i) => {
        const [heading, ...lines] = section.split('\n');
        return <div key={i} style={{marginBottom:56}}>
          <div style={{fontSize:16,letterSpacing:4,textTransform:'uppercase',color:'#d9b071',marginBottom:16}}>{heading}</div>
          {lines.map((line, j) => <div key={j} style={{fontSize:24,lineHeight:1.6,color:'#e5dfd5'}}>{line}</div>)}
        </div>;
      })}
    </div>
    </> : title ? <>
    <AbsoluteFill style={{background:'radial-gradient(ellipse at center, rgba(4,9,15,.55), rgba(4,9,15,.88))', pointerEvents:'none'}}/>
    {/* Staggered entrance; the text clears before the next scene dissolves in. */}
    <AbsoluteFill data-otio-title style={{alignItems:'center',justifyContent:'center',textAlign:'center',padding:'0 120px',color:'#fffaf1'}}>
      <div style={{fontSize:18,letterSpacing:5,textTransform:'uppercase',color:'#d9b071',marginBottom:26,opacity:titleIn(0.5),...reveal(titleIn(0.5))}}>{clip.eyebrow}</div>
      <div style={{fontFamily:'Georgia, serif',fontWeight:400,fontSize:84,lineHeight:1.05,color:'#fffaf1',opacity:titleIn(0.9),transform:`translateY(${(1-titleIn(0.9))*14}px)`}}>{clip.name}</div>
      <div style={{width:64,height:3,background:'#d9b071',margin:'30px auto',...reveal(titleIn(1.6))}}/>
      {captions && <div style={{fontSize:26,lineHeight:1.45,maxWidth:880,color:'#e5dfd5',opacity:titleIn(2.0)}}>{clip.caption}</div>}
    </AbsoluteFill>
    </> : lower ? <div data-otio-lower-third style={{position:'absolute',left:64,bottom:64,display:'flex',flexDirection:'column',alignItems:'flex-start'}}>
      {clip.eyebrow && <div style={{background:'#d9b071',color:'#14181c',font:'700 17px/1 Arial, Helvetica, sans-serif',letterSpacing:2,padding:'8px 14px',...reveal(lowerIn(4))}}>{clip.eyebrow}</div>}
      <div style={{background:'rgba(14,18,22,.9)',color:'#fffaf1',fontFamily:'Georgia, serif',fontSize:34,lineHeight:1,padding:'14px 18px',whiteSpace:'nowrap',...reveal(lowerIn(0))}}>{clip.name}</div>
    </div> : <>
    <AbsoluteFill style={{background: 'linear-gradient(180deg, rgba(4,9,15,.18), transparent 36%, rgba(4,9,15,.75))', pointerEvents: 'none'}}/>
    {clip.eyebrow && <div data-otio-eyebrow style={{position:'absolute',top:40,right:48,maxWidth:640,textAlign:'right',color:'#f6ede0',fontSize:18,fontWeight:600,letterSpacing:2,textShadow:'0 1px 4px rgba(0,0,0,.85)'}}>{clip.eyebrow}</div>}
    <div style={{position:'absolute',bottom:150,left:60,right:60,color:'#fffaf1'}}>
      <div style={{width:42,height:3,background:'#d9b071',marginBottom:22}}/>
      <h2 style={{color:'#fffaf1',fontFamily:'Georgia, serif',fontWeight:400,fontSize:66,lineHeight:1.03,margin:0,maxWidth:950}}>{clip.name}</h2>
    </div>
    </>}
    {/* Closed captions: the narration as subtitles, white on a solid box so they read on any picture. */}
    {/* While a lower third is up, captions move to the top of the frame, as broadcasters do. */}
    {captions && !title && !credits && clip.caption && <div data-otio-cc style={{position:'absolute',left:'10%',right:'10%',...(lowerOn ? {top:36} : {bottom:36}),textAlign:'center'}}>
      <span style={{background:'rgba(0,0,0,.82)',color:'#fff',font:'500 30px/1.5 Arial, Helvetica, sans-serif',padding:'3px 12px',boxDecorationBreak:'clone',WebkitBoxDecorationBreak:'clone'}}>{subtitleAt(subtitleChunks(clip.caption), progress)}</span>
    </div>}
    {!credits && clip.credit && <div data-otio-credit style={{position:'absolute',bottom:22,right:36,color:'#e5dfd5',fontSize:15,letterSpacing:1,textShadow:'0 1px 3px rgba(0,0,0,.8)'}}>{clip.credit}</div>}
  </AbsoluteFill>;
}

/** The film itself: shared by the browser player and the MP4 render. */
export function Composition({projection, motion, captions}: CompositionProps) {
  const frame = useCurrentFrame();
  const level = fadeLevel(frame, projection.durationFrames, projection.fadeInFrames, projection.fadeOutFrames);
  return <AbsoluteFill style={{background:'#000',fontFamily:'Arial, sans-serif'}}>
    <AbsoluteFill data-otio-fade={level} style={{opacity:level}}>
    {projection.clips.map(clip => <Sequence key={clip.id} from={clip.startFrame} durationInFrames={clip.durationFrames} premountFor={Math.round(projection.fps)} name={clip.name}>
      {clip.kind === 'audio'
        ? <Audio src={clip.url} trimBefore={Math.round(clip.sourceStartSeconds * projection.fps)} volume={clip.gain * level} />
        : <Visual clip={clip} fps={projection.fps} motion={motion} captions={captions} level={level}/>}
    </Sequence>)}
    </AbsoluteFill>
  </AbsoluteFill>;
}
