	$.tzsemform.typeList.push(
		{
			id:"fsummary",
			name:"Summary",
			control_category:3
		}
	);
	$.tzsemform.controls[ 'fsummary' ] = function(){};
	$.extend(
		$.tzsemform.controls[ 'fsummary' ].prototype,
		$.tzsemform.controls[ 'ffields' ].prototype,
		{
			title:"Summary",
			ftype:"fsummary",
			fields:"",
			titleClassname:"summary-field-title",
			valueClassname:"summary-field-value",
			display:function()
				{
					return '<div class="fields '+this.name+'" id="field'+this.form_identifier+'-'+this.index+'"><div class="arrow ui-icon ui-icon-play "></div><div title="Delete" class="remove ui-icon ui-icon-trash "></div><div title="Duplicate" class="copy ui-icon ui-icon-copy "></div><label>'+$.tzsemform.htmlEncode(this.title)+''+((this.required)?"*":"")+'</label><div class="dfield"><span class="uh">'+$.tzsemform.htmlEncode(this.userhelp)+'</span></div><div class="clearer"></div></div>';
				},
			editItemEvents:function()
				{
					$.tzsemform.controls[ 'ffields' ].prototype.editItemEvents.call(this);
				}
	});