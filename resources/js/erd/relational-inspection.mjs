import { parallelGroups } from './table-view.mjs';

/** Hover intent and explicit selection have separate, deterministic lifetimes. */
export function createInspectionController({show,hide,schedule=setTimeout,cancel=clearTimeout}) {
    let hovered=null, visible=null, selected=null, timer;
    const stop=()=>{if(timer!==undefined)cancel(timer);timer=undefined;};
    return {
        enter(id){
            if(selected||hovered===id)return;
            stop();hovered=id;
            if(visible===id)return;
            timer=schedule(()=>{timer=undefined;if(hovered===id&&!selected){visible=id;show(id,false);}},220);
        },
        leave(id,next=null){
            if(next===id||selected)return;
            stop();hovered=null;
            timer=schedule(()=>{timer=undefined;if(!hovered&&!selected){visible=null;hide();}},120);
        },
        select(id){stop();hovered=null;selected=id;visible=id;show(id,true);},
        clear(){stop();hovered=visible=selected=null;hide();},
        destroy(){this.clear();},
    };
}

export function placeInspectionCard(anchor,card,viewport) {
    const gap=14,pad=12;
    let left=anchor.left+(anchor.right-anchor.left)/2-card.width/2;
    let top=anchor.bottom+gap;
    if(top+card.height>viewport.height-pad)top=anchor.top-gap-card.height;
    return {left:Math.max(pad,Math.min(left,viewport.width-card.width-pad)),top:Math.max(pad,Math.min(top,viewport.height-card.height-pad))};
}

/** One stationary card per canvas; no pointermove listener or cursor chasing. */
export function installRelationalInspection(container) {
    if(!container)return()=>{};
    const card=document.createElement('section');
    card.className='rel-relationship-tooltip';card.id=`erd-relation-${container.dataset.inspectionId??'details'}`;
    card.hidden=true;card.setAttribute('aria-label','Relationship details');
    const heading=document.createElement('header'),title=document.createElement('strong'),close=document.createElement('button');
    close.type='button';close.textContent='×';close.setAttribute('aria-label','Close relationship details');
    heading.append(title,close);
    const body=document.createElement('div');body.className='rel-inspection-body';
    const footer=document.createElement('footer');card.append(heading,body,footer);document.body.append(card);
    let anchor,selectedId=null;
    const scope=window.Alpine.$data(container);
    const instance=window.Alpine.store('flow')?.get(scope._id)??scope;
    const flow=()=>instance;
    function clearHighlights(){
        container.querySelectorAll('.rel-dependency-active,.rel-column-active,.rel-relationship-selected').forEach(el=>{
            el.classList.remove('rel-dependency-active','rel-column-active','rel-relationship-selected');
        });
    }
    function members(id){
        const f=flow(),edge=f.getEdge(id),root=container.closest('.relational-board');
        const grouped=root&&window.Alpine.$data(root).viewState?.groupParallelRelationships;
        return edge?(grouped?parallelGroups(f.edges).get(id)??[edge]:[edge]):[];
    }
    const controller=createInspectionController({show(id,pinned){
        const f=flow(),edges=members(id),edge=edges[0];if(!edge)return;
        card.hidden=false;card.dataset.pinned=String(pinned);card.setAttribute('role',pinned?'region':'tooltip');
        close.hidden=!pinned;
        title.textContent=`${f.getNode(edge.source)?.data.name??edge.source} → ${f.getNode(edge.target)?.data.name??edge.target}`;
        body.replaceChildren(...edges.map(e=>{
            const row=document.createElement('p');row.textContent=`${e.data?.fromColumn??''} → ${e.data?.toColumn??''}`;
            if(e.data?.relationshipName)row.title=e.data.relationshipName;
            return row;
        }));
        footer.textContent=[edge.data?.cardinality,edge.data?.optional?'Optional reference':'Required reference',edges.length>1?`${edges.length} relationships`:null].filter(Boolean).join(' · ');
        const bounds=card.getBoundingClientRect();
        let position;
        if(pinned){
            const canvas=container.getBoundingClientRect();position={left:Math.max(12,Math.min(canvas.right-bounds.width-20,innerWidth-bounds.width-12)),top:Math.min(canvas.top+20,innerHeight-bounds.height-12)};
        }else{
            const label=container.querySelector(`[data-erd-edge-label="${CSS.escape(id)}"]`);
            const rect=label?.getBoundingClientRect();
            const target=rect&&rect.bottom>0&&rect.top<innerHeight&&rect.right>0&&rect.left<innerWidth?label:anchor;
            position=placeInspectionCard(target?.getBoundingClientRect()??{left:20,right:40,top:80,bottom:100},{width:bounds.width,height:bounds.height},{width:innerWidth,height:innerHeight});
        }
        card.style.left=`${position.left}px`;card.style.top=`${Math.max(12,position.top)}px`;
        clearHighlights();
        if(pinned){
            if(selectedId&&selectedId!==id)for(const previous of members(selectedId)){previous.selected=false;f.selectedEdges?.delete(previous.id);}
            selectedId=id;
            for(const e of edges){
                e.selected=true;f.selectedEdges?.add(e.id);
                container.querySelector(`[data-flow-edge-id="${CSS.escape(e.id)}"]`)?.classList.add('rel-relationship-selected');
                for(const[nodeId,columnId]of[[e.source,e.data?.fromColumnId],[e.target,e.data?.toColumnId]]){
                    const node=container.querySelector(`[data-flow-node-id="${CSS.escape(nodeId)}"]`);node?.classList.add('rel-dependency-active');
                    node?.querySelector(`[data-board-column="${CSS.escape(columnId??'')}"]`)?.classList.add('rel-column-active');
                }
            }
        }
    },hide(){
        card.hidden=true;clearHighlights();
        if(selectedId){for(const e of members(selectedId)){e.selected=false;flow().selectedEdges?.delete(e.id);}selectedId=null;}
    }});
    const relation=target=>target?.closest?.('[data-erd-description]');
    const idFor=target=>relation(target)?.closest('[data-flow-edge-id]')?.dataset.flowEdgeId;
    const over=event=>{const id=idFor(event.target);if(id){anchor=event.type==='pointerover'?{getBoundingClientRect:()=>({left:event.clientX,right:event.clientX+1,top:event.clientY,bottom:event.clientY+1})}:relation(event.target);controller.enter(id);}};
    const out=event=>{const id=idFor(event.target);if(id)controller.leave(id,idFor(event.relatedTarget));};
    const select=event=>{
        if(event.type==='keydown'&&!['Enter',' '].includes(event.key))return;
        const id=idFor(event.target);if(!id)return;
        if(event.type==='keydown')event.preventDefault();anchor=relation(event.target);controller.select(id);
    };
    const click=event=>{if(idFor(event.target))select(event);else if(!card.contains(event.target))controller.clear();};
    const escape=event=>{if(event.key==='Escape')controller.clear();};
    const camera=()=>{if(!selectedId)controller.clear();};
    const outside=event=>{if(!container.contains(event.target)&&!card.contains(event.target))controller.clear();};
    const changed=()=>controller.clear();
    close.addEventListener('click',()=>controller.clear());
    container.addEventListener('pointerover',over);container.addEventListener('pointerout',out);
    container.addEventListener('focusin',over);container.addEventListener('focusout',out);
    container.addEventListener('click',click);container.addEventListener('keydown',select);
    container.addEventListener('flow-viewport-change',camera);container.addEventListener('flow-node-drag-start',camera);
    document.addEventListener('keydown',escape);document.addEventListener('pointerdown',outside);
    window.addEventListener('erd-canvas-changed',changed);
    return()=>{
        controller.destroy();card.remove();
        container.removeEventListener('pointerover',over);container.removeEventListener('pointerout',out);
        container.removeEventListener('focusin',over);container.removeEventListener('focusout',out);
        container.removeEventListener('click',click);container.removeEventListener('keydown',select);
        container.removeEventListener('flow-viewport-change',camera);container.removeEventListener('flow-node-drag-start',camera);
        document.removeEventListener('keydown',escape);document.removeEventListener('pointerdown',outside);
        window.removeEventListener('erd-canvas-changed',changed);
    };
}
if(typeof window!=='undefined')window.installRelationalInspection=installRelationalInspection;
