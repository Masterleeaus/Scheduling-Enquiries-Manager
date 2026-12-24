/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, js/fields-admin/20_fbuilder.ftextarea.ds.js. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */
	$.tzsemform.typeList.push(
		{
			id:"ftextareads",
			name:"Text Area DS",
			control_category:20
		}
	);
	$.tzsemform.controls[ 'ftextareads' ] = function(){ this.init(); };
	$.extend(
		$.tzsemform.controls[ 'ftextareads' ].prototype,
		$.tzsemform.controls[ 'ftextarea' ].prototype,
		{
			ftype:"ftextareads",
			display:function()
				{
					return '<div class="fields '+this.name+'" id="field'+this.form_identifier+'-'+this.index+'"><div class="arrow ui-icon ui-icon-play "></div><div title="Delete" class="remove ui-icon ui-icon-trash "></div><div title="Duplicate" class="copy ui-icon ui-icon-copy "></div><label>'+$.tzsemform.htmlEncode(this.title)+''+((this.required)?"*":"")+'</label><div class="dfield"><span class="uh">'+$.tzsemform.htmlEncode(this.userhelp)+'</span></div><div class="clearer"></div></div>';
				},
			editItemEvents:function()
				{
					$.tzsemform.controls[ 'ftextarea' ].prototype.editItemEvents.call(this);					
				}		
		}
	);