/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/* Threshold Dashboard adapter for the shared card chrome (js/cards.js),
 * cloned from the Service Check and MikroTik dashboard adapters. The
 * CactiCards controller owns drag/keyboard reorder, the per-card tools and the
 * debounced layout save; this adapter maps those hooks to thold_graph.php's
 * endpoints and adds the multi-select Site filter, Cacti's timespan (a preset
 * or a custom From/To range), the auto-refresh interval and a manual
 * refresh-all. */

var tholdDashPage = 'thold_graph.php';

/* Build a POST payload, adding the CSRF token, the grid's Site scope and the
 * timespan the page shows, so a card is not rendered for a timespan another
 * tab has since chosen. The raw attributes are read because .data() turns
 * "0" (No Site) into a number. */
function tholdDashPost(grid, extra) {
	return $.extend({
		__csrf_magic: csrfMagicToken,
		site: $(grid).attr('data-scope') || '-1',
		span_preset: $(grid).attr('data-span-preset'),
		span_begin: $(grid).attr('data-span-begin'),
		span_end: $(grid).attr('data-span-end')
	}, extra);
}

/* Re-render the dashboard in place through Cacti's ajax page loader rather
 * than a full browser navigation. Forced so re-selecting a URL that matches
 * the current one (e.g. after changing the refresh interval) still reloads. */
function tholdDashLoad(url) {
	var sep = url.indexOf('?') === -1 ? '?' : '&';

	loadPageNoHeader(url + sep + 'header=false', false, true);
}

/* Make a container's sortable headers focusable and screen-reader friendly. */
function tholdDashPrepSortHeaders(container) {
	$(container).find('th.tholdDashSortable').each(function() {
		var th = $(this);

		if (th.attr('tabindex') === undefined) {
			th.attr('tabindex', '0');
		}

		if (th.attr('aria-sort') === undefined) {
			th.attr('aria-sort', 'none');
		}
	});
}

/* Show (or clear) a layout-save error in the toolbar's live-region status span
 * so a rejected save is not silently lost on the next reload. */
function tholdDashShowSaveStatus(message) {
	var status = $('.tholdDashSaveStatus');

	if (message) {
		status.text(message).prop('hidden', false);
	} else {
		status.text('').prop('hidden', true);
	}
}

/* The sort key of a cell: its data-sort-value when set, else its text;
 * numeric columns parse to a number so 9 sorts below 10. */
function tholdDashCellValue(cell, numeric) {
	var raw = cell.length ? (cell.attr('data-sort-value') !== undefined ? cell.attr('data-sort-value') : cell.text()) : '';

	if (numeric) {
		var value = Number.parseFloat(raw);

		return Number.isNaN(value) ? 0 : value;
	}

	return String(raw || '').trim().toLowerCase();
}

/* Sort a card table by the clicked column header, toggling asc/desc. */
function tholdDashSortTable(header) {
	var th      = $(header);
	var tbody   = th.closest('table').children('tbody').first();
	var index   = th.index();
	var numeric = th.attr('data-sort') === 'num';
	var asc     = th.attr('aria-sort') !== 'ascending';

	th.siblings('th.tholdDashSortable').attr('aria-sort', 'none');
	th.attr('aria-sort', asc ? 'ascending' : 'descending');

	var rows = tbody.children('tr').get();

	rows.sort(function(a, b) {
		var x = tholdDashCellValue($(a).children().eq(index), numeric);
		var y = tholdDashCellValue($(b).children().eq(index), numeric);

		if (x < y) {
			return asc ? -1 : 1;
		}

		if (x > y) {
			return asc ? 1 : -1;
		}

		return 0;
	});

	tbody.append(rows);
}

/* Delegate clicks and keyboard activation on a container's sortable headers. */
function tholdDashBindSort(container, namespace) {
	tholdDashPrepSortHeaders(container);

	$(container).off('click.' + namespace).on('click.' + namespace, 'th.tholdDashSortable', function() {
		tholdDashSortTable(this);
	});

	$(container).off('keydown.' + namespace).on('keydown.' + namespace, 'th.tholdDashSortable', function(event) {
		if (event.key === 'Enter' || event.key === ' ' || event.key === 'Spacebar') {
			event.preventDefault();
			tholdDashSortTable(this);
		}
	});
}

/* Cacti's page timer reads the refreshPage, refreshMSeconds and
 * refreshIsLogout globals, and while the dashboard is shown with Refresh set
 * they point at it. Once the grid has left the screen without another
 * dashboard grid taking its place, put back the timer Cacti's footer arms
 * without a page refresh (data-core-timer), so the dashboard cannot be loaded
 * over the page shown now. A MutationObserver survives Cacti's timer sweep on
 * ajax navigation and runs after the new page has been swapped in. */
function tholdDashGuardPageTimer(grid) {
	var timer  = $(grid).data('coreTimer');
	var target = $('body').get(0);

	if (window.tholdDashTimerGuard) {
		window.tholdDashTimerGuard.disconnect();
		window.tholdDashTimerGuard = null;
	}

	if (!timer || !target || typeof window.MutationObserver !== 'function') {
		return;
	}

	var observer = new MutationObserver(function() {
		if ($(grid).closest('body').length) {
			return;
		}

		observer.disconnect();

		if (window.tholdDashTimerGuard === observer) {
			window.tholdDashTimerGuard = null;
		}

		if ($('#thold_dashboard').length || typeof window.refreshPage !== 'string' || !/plugins\/thold\/thold_graph\.php\?action=dashboard\b/.test(window.refreshPage)) {
			return;
		}

		if (typeof window.myRefresh !== 'undefined') {
			clearTimeout(window.myRefresh);
		}

		window.refreshIsLogout = timer.logout === true;
		window.refreshPage     = timer.page || ((window.urlPath || '/') + 'index.php');

		// Cacti's "never" timers (99999999 s) exceed what setTimeout() accepts.
		window.refreshMSeconds = timer.seconds * 1000 <= 2147483647 ? timer.seconds * 1000 : undefined;

		if (typeof window.refreshMSeconds !== 'undefined' && typeof window.setupPageTimeout === 'function') {
			window.setupPageTimeout();
		}
	});

	observer.observe(target, {childList: true, subtree: true});
	window.tholdDashTimerGuard = observer;
}

/* The value of a Site filter selection: the selected site ids in ascending
 * order joined by ',', or -1 (all Sites) when All Sites (-1) is selected or
 * nothing is. */
function tholdDashSiteValue(selected) {
	var values = (selected || []).map(function(value) {
		return Number.parseInt(value, 10);
	}).filter(function(value) {
		return !Number.isNaN(value);
	}).sort(function(a, b) {
		return a - b;
	});

	return values.length && values.indexOf(-1) === -1 ? values.join(',') : '-1';
}

/* Apply the Site filter's All Sites rule after the user checked or unchecked
 * a value: All Sites (-1) clears every other Site, any other Site clears All
 * Sites, and an empty selection becomes All Sites. */
function tholdDashSiteExclusive(selected, value, checked) {
	var all    = String(value) === '-1';
	var values = (selected || []).map(String).filter(function(option) {
		return !checked || (all ? option === '-1' : option !== '-1');
	});

	return values.length ? values : ['-1'];
}

/* Wire the multi-select Site filter (select#site.tholdSiteFilter). Where
 * Cacti ships select2 the filter carries core's select2-multi-count class and
 * applySkin() turns it into its "N Selected" control; the All Sites rule runs
 * through select2's own events so the open dropdown redraws. Older Cacti
 * releases get jQuery UI MultiSelect. Either way the dashboard reloads once,
 * when the closed selection differs from the current scope. */
function tholdDashSiteFilter(scope) {
	$('select.tholdSiteFilter').each(function() {
		var filter = $(this);

		function apply() {
			var site = tholdDashSiteValue(filter.val());

			if (site !== String(scope) && filter.data('url')) {
				tholdDashLoad(filter.data('url') + encodeURIComponent(site));
			}
		}

		function redraw(instance) {
			if (instance && instance.results && instance.results.setClasses) {
				instance.results.setClasses();
			}
		}

		filter.off('.tholdSite');

		if (filter.hasClass('select2-multi-count')) {
			filter.on('select2:select.tholdSite', function(event) {
				var instance = filter.data('select2');

				if (!instance) {
					return;
				}

				if (String(event.params.data.id) === '-1') {
					filter.find('option:selected').not('[value="-1"]').each(function() {
						instance.trigger('unselect', {data: {id: this.value, text: $(this).text(), element: this}});
					});
				} else {
					var all = filter.find('option[value="-1"]:selected');

					if (all.length) {
						instance.trigger('unselect', {data: {id: '-1', text: all.text(), element: all.get(0)}});
					}
				}

				redraw(instance);
			}).on('select2:unselect.tholdSite', function() {
				var instance = filter.data('select2');
				var all      = filter.find('option[value="-1"]');

				if (instance && all.length && !filter.find('option:selected').length) {
					instance.trigger('select', {data: {id: '-1', text: all.text(), element: all.get(0)}});
				}

				redraw(instance);
			}).on('select2:close.tholdSite', apply);
		} else if (typeof $.fn.multiselect === 'function') {
			filter.multiselect({
				noneSelectedText: filter.data('selectAllText'),
				selectedText: filter.data('selectedText'),
				selectedList: 2,
				header: false,
				height: 'auto',
				click: function(event, ui) {
					// The widget updates the <option>s only after this callback returns.
					setTimeout(function() {
						filter.val(tholdDashSiteExclusive(filter.val(), ui.value, ui.checked));
						filter.multiselect('refresh');
					}, 0);
				},
				close: apply
			});
		} else {
			filter.on('change.tholdSite', apply);
		}
	});
}

/* Wire the dashboard grid to the shared card chrome plus the plugin's extras. */
function initTholdDashboard() {
	$(function() {
		var grid = $('#thold_dashboard').get(0);

		if (!grid || !window.CactiCards) {
			return;
		}

		var reload = String($(grid).data('reload') || 'thold_graph.php?action=dashboard');

		tholdDashGuardPageTimer(grid);

		function syncAddOptions() {
			var add = $('#thold_dashboard_add');

			if (!add.length || typeof tholdDashCatalog === 'undefined') {
				return;
			}

			var present = {};

			$(grid).find('.ccCard').each(function() {
				present[$(this).data('card')] = true;
			});

			add.find('option').slice(1).remove();

			$.each(tholdDashCatalog, function(key, title) {
				if (!present[key]) {
					add.append($('<option>').val(key).text(title));
				}
			});

			add.prop('disabled', add.find('option').length === 1);
		}

		// Every card request goes through fetchCard(), which tags it with the
		// card's next generation; a response a newer request for the same card
		// has superseded resolves to null and leaves the live card as it is.
		// A refresh reads live data; adding a card back reads the thold run's
		// snapshot like the page does.
		var cardGeneration = {};

		function fetchCard(id, expanded, live) {
			var generation = (cardGeneration[id] || 0) + 1;

			cardGeneration[id] = generation;

			return $.post(tholdDashPage, tholdDashPost(grid, {action: 'dashboard_card', card: id, expanded: expanded ? '1' : '0', live: live ? '1' : '0'}), null, 'json').then(function(d) {
				if (cardGeneration[id] !== generation) {
					return null;
				}

				return d && d.html ? d.html : null;
			});
		}

		function maximize(card) {
			var dialog = $('#thold_dashboard_dialog');

			if (!dialog.length) {
				return;
			}

			// The card body is server-rendered markup escaped by html_escape().
			dialog.empty().append($('<div class="ccDialogBody">').html($(card).find('.ccCardBody').html() || ''));

			tholdDashBindSort(dialog, 'tholddlgsort');

			dialog.dialog({
				modal: true,
				appendTo: 'body',
				width: Math.min(900, $(window).width() - 40),
				title: $(card).find('.ccTitle').text()
			});
		}

		var adapter = {
			addControl: 'thold_dashboard_add',

			// The shared controller calls applyTheme after every swap, which
			// re-enhances the sort headers of freshly inserted markup.
			applyTheme: function(g) {
				tholdDashPrepSortHeaders(g);
			},

			fetchCard: function(id, state) {
				return fetchCard(id, state && state.expanded, true);
			},

			onAddCard: function(id) {
				return fetchCard(id, false, false);
			},

			onLayoutChange: function(state) {
				var expanded = {};

				$.each(state.order, function(index, id) {
					if (state.cards[id] && state.cards[id].expanded) {
						expanded[id] = true;
					}
				});

				$.post(tholdDashPage, tholdDashPost(grid, {
					action: 'dashboard_layout',
					layout: JSON.stringify({order: state.order, expanded: expanded})
				}), null, 'json').done(function(d) {
					tholdDashShowSaveStatus(d && d.error ? d.error : '');
				});

				syncAddOptions();
			},

			maximize: function(id, mode, card) {
				maximize(card);
			}
		};

		CactiCards.init(grid, adapter);
		syncAddOptions();
		tholdDashBindSort(grid, 'tholdsort');

		// Cacti 1.2.x upgrades the Add card <select> to Select2, which emits a
		// jQuery 'change' but not the native event the shared controller
		// listens for, so forward it (guarding re-entry and the controller's
		// own value reset).
		var addSelect = $('#thold_dashboard_add');
		var bridging  = false;

		addSelect.off('change.tholdBridge').on('change.tholdBridge', function() {
			if (bridging || !addSelect.val()) {
				return;
			}

			bridging = true;
			addSelect.get(0).dispatchEvent(new Event('change', {bubbles: true}));
			bridging = false;
		});

		tholdDashSiteFilter($(grid).attr('data-scope'));

		// A timespan preset goes through Cacti's session timespan, shared with
		// the graph pages. 'Custom' is only shown while a custom range is active.
		$('#thold_dashboard_timespan').off('change.thold').on('change.thold', function() {
			if ($(this).val() !== '0') {
				tholdDashLoad(reload + '&predefined_timespan=' + encodeURIComponent($(this).val()));
			}
		});

		// A custom From/To range: Cacti's timespan code treats posted dates that
		// differ from the session (or the 'custom' flag) as a custom range.
		$('#thold_dashboard_range').off('click.thold').on('click.thold', function() {
			var from = $('#thold_dashboard_date1').val();
			var to   = $('#thold_dashboard_date2').val();

			if (from && to) {
				tholdDashLoad(reload + '&custom=1&date1=' + encodeURIComponent(from) + '&date2=' + encodeURIComponent(to));
			}
		});

		$('#thold_dashboard_date1, #thold_dashboard_date2').off('keydown.thold').on('keydown.thold', function(event) {
			if (event.key === 'Enter') {
				event.preventDefault();
				$('#thold_dashboard_range').trigger('click');
			}
		});

		// Changing the interval persists the preference through a CSRF-protected
		// POST, then re-renders so Cacti's page refresh arms the new interval.
		$('#thold_dashboard_refresh').off('change.thold').on('change.thold', function() {
			$.post(tholdDashPage, tholdDashPost(grid, {action: 'dashboard_refresh', refresh: $(this).val()}), null, 'json').always(function() {
				tholdDashLoad(reload);
			});
		});

		$('#thold_dashboard_refresh_now').off('click.thold').on('click.thold', function() {
			var icon    = $(this).find('.fa, .fas');
			var cards = $(grid).find('.ccCard').get();

			if (!cards.length) {
				return;
			}

			icon.addClass('fa-spin');

			// One request for every card, so the server works the data out once.
			// A card a newer request has superseded keeps its own response.
			var expanded    = {};
			var generations = {};

			$.each(cards, function(index, card) {
				var id = $(card).data('card');

				expanded[id]       = $(card).hasClass('ccCardExpanded');
				generations[id]    = (cardGeneration[id] || 0) + 1;
				cardGeneration[id] = generations[id];
			});

			$.post(tholdDashPage, tholdDashPost(grid, {action: 'dashboard_cards', cards: JSON.stringify(expanded)}), null, 'json').done(function(d) {
				$.each(cards, function(index, card) {
					var id   = $(card).data('card');
					var html = d && d.cards ? d.cards[id] : null;

					if (html && cardGeneration[id] === generations[id] && window.CactiCards) {
						CactiCards.replaceCard(grid, adapter, card, html, expanded[id]);
					}
				});
			}).always(function() {
				icon.removeClass('fa-spin');
			});
		});
	});
}

/* Lets the Node regression tests under tests/js load the Site filter rules. */
if (typeof module !== 'undefined' && module.exports) {
	module.exports = {
		tholdDashSiteValue: tholdDashSiteValue,
		tholdDashSiteExclusive: tholdDashSiteExclusive
	};
}
