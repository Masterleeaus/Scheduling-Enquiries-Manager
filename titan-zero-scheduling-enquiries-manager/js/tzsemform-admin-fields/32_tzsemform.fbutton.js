/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, js/fields-admin/32_fbuilder.fbutton.js. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */
	$.tzsemform.typeList.push(
		{
			id:"fButton",
			name:"Button",
			control_category:3
		}
	);
	$.tzsemform.controls[ 'fButton' ]=function(){};
	$.extend(
		$.tzsemform.controls[ 'fButton' ].prototype,
		$.tzsemform.controls[ 'ffields' ].prototype,
		{
			ftype:"fButton",
            sType:"button", // button, reset, calculate
            sValue:"button",
            sOnclick:"",
			userhelp:"A description of the section goes here.",
			display:function()
				{
					return '<div class="fields '+this.name+'" id="field'+this.form_identifier+'-'+this.index+'"><div class="arrow ui-icon ui-icon-play "></div><div title="Delete" class="remove ui-icon ui-icon-trash "></div><div title="Duplicate" class="copy ui-icon ui-icon-copy "></div><label>'+$.tzsemform.htmlEncode(this.title)+''+((this.required)?"*":"")+'</label><div class="dfield"><span class="uh">'+$.tzsemform.htmlEncode(this.userhelp)+'</span></div><div class="clearer"></div></div>';
				},
			editItemEvents:function()
				{
					$.tzsemform.controls[ 'ffields' ].prototype.editItemEvents.call(this);
				}
	});