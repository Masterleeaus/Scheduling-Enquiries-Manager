/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, js/fields-admin/22_fbuilder.fradio.ds.js. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */
	$.tzsemform.typeList.push(
		{
			id:"fradiods",
			name:"Radio Btns DS",
			control_category:20
		}
	);
	$.tzsemform.controls[ 'fradiods' ] = function(){ this.init(); };
	$.extend(
		$.tzsemform.controls[ 'fradiods' ].prototype,
		$.tzsemform.controls[ 'fradio' ].prototype,
		{
			ftype:"fradiods",
			display:function()
				{
					return '<div class="fields '+this.name+'" id="field'+this.form_identifier+'-'+this.index+'"><div class="arrow ui-icon ui-icon-play "></div><div title="Delete" class="remove ui-icon ui-icon-trash "></div><div title="Duplicate" class="copy ui-icon ui-icon-copy "></div><label>'+$.tzsemform.htmlEncode(this.title)+''+((this.required)?"*":"")+'</label><div class="dfield"><span class="uh">'+$.tzsemform.htmlEncode(this.userhelp)+'</span></div><div class="clearer"></div></div>';
				},
			editItemEvents:function()
				{
					$.tzsemform.controls[ 'fradio' ].prototype.editItemEvents.call(this);						
				}
		}
	);