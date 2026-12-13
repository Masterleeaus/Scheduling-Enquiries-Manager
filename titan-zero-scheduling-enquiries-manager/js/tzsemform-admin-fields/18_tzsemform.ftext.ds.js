	$.tzsemform.typeList.push(
		{
			id:"ftextds",
			name:"Line Text DS",
			control_category:20
		}
	);
	$.tzsemform.controls[ 'ftextds' ]=function(){  this.init();  };
	$.extend(
		$.tzsemform.controls[ 'ftextds' ].prototype,
		$.tzsemform.controls[ 'ftext' ].prototype,
		{
			ftype:"ftextds",
			display:function()
				{
					return '<div class="fields '+this.name+'" id="field'+this.form_identifier+'-'+this.index+'"><div class="arrow ui-icon ui-icon-play "></div><div title="Delete" class="remove ui-icon ui-icon-trash "></div><div title="Duplicate" class="copy ui-icon ui-icon-copy "></div><label>'+$.tzsemform.htmlEncode(this.title)+''+((this.required)?"*":"")+'</label><div class="dfield"><span class="uh">'+$.tzsemform.htmlEncode(this.userhelp)+'</span></div><div class="clearer"></div></div>';
				},
			editItemEvents:function()
				{
					$.tzsemform.controls[ 'ftext' ].prototype.editItemEvents.call(this);					
				}
		}
	);