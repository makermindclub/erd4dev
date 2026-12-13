/** Click to reveal a neighbor, or pull its pending connector into free canvas space. */
if(typeof document!=='undefined')document.addEventListener('alpine:init',()=>{
 window.Alpine.data('erdRelatedTables',()=>({
    open:false,loading:null,drag:null,ignoreClick:false,origin:null,
    init(){this.origin=this.$el;},
    async reveal(tableId,position=null){
        if(this.loading)return;
        this.loading=tableId;
        try{await this.$wire.revealRelatedTable(this.node.id,tableId,position);this.open=false;}
        finally{this.loading=null;this.drag=null;}
    },
    start(event,table){
        if(event.button!==0||this.loading)return;
        event.currentTarget.setPointerCapture(event.pointerId);
        this.drag={table,startX:event.clientX,startY:event.clientY,x:event.clientX,y:event.clientY,moved:false};
    },
    move(event){
        if(!this.drag)return;
        this.drag.x=event.clientX;this.drag.y=event.clientY;
        this.drag.moved=Math.hypot(this.drag.x-this.drag.startX,this.drag.y-this.drag.startY)>18;
    },
    finish(event){
        const drag=this.drag;if(!drag)return;
        this.drag=null;
        if(drag.moved){
            this.ignoreClick=true;
            const point=this.$flow.screenToFlowPosition(event.clientX,event.clientY);
            this.reveal(drag.table.id,{x:point.x-190,y:point.y-48});
        }
    },
    click(tableId){if(this.ignoreClick){this.ignoreClick=false;return;}this.reveal(tableId);},
    get ghostStyle(){
        if(!this.drag?.moved)return{};
        const point=this.$flow.screenToFlowPosition(this.drag.x,this.drag.y);
        return{left:(point.x-this.node.position.x-190-this.origin.offsetLeft)+'px',top:(point.y-this.node.position.y-48-this.origin.offsetTop)+'px'};
    },
 }));
});
