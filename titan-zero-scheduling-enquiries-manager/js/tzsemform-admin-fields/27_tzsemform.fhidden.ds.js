	$.tzsemform.typeList.push(
		{
			id:"fhiddends",
			name:"Hidden DS",
			control_category:20
		}
	);
	$.tzsemform.controls[ 'fhiddends' ]=function(){ this.init(); };
	$.extend(
		$.tzsemform.controls[ 'fhiddends' ].prototype,
		$.tzsemform.controls[ 'fhidden' ].prototype,
		{
			ftype:"fhiddends",
			display:function()
				{
					return '<div class="fields '+this.name+'" id="field'+this.form_identifier+'-'+this.index+'"><div class="arrow ui-icon ui-icon-play "></div><div title="Delete" class="remove ui-icon ui-icon-trash "></div><div title="Duplicate" class="copy ui-icon ui-icon-copy "></div><label>'+$.tzsemform.htmlEncode(this.title)+''+((this.required)?"*":"")+'</label><div class="dfield"><span class="uh">'+$.tzsemform.htmlEncode(this.userhelp)+'</span></div><div class="clearer"></div></div>';
				},
			editItemEvents:function()
				{
					$.tzsemform.controls[ 'fhidden' ].prototype.editItemEvents.call(this);
					this.editItemEventsDS();
				}
		}
	);