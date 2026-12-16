(() => {
	const body = document.getElementById('meetingBody');
	const swal = window.Swal.mixin({
		heightAuto: false,
		confirmButtonColor: '#1D356D',
		cancelButtonColor: '#64748B',
		cancelButtonText: 'Batal',
		reverseButtons: true,
		focusCancel: true,
	});

	/* ---- Map ---- */
	const mapEl = document.getElementById('meetMap');
	if (body && mapEl) {
		const editable = body.dataset.editable === '1';
		const hint = document.getElementById('mapHint');
		const latInput = document.getElementById('meetingLat');
		const lngInput = document.getElementById('meetingLng');
		const submitBtn = document.getElementById('meetingSubmit');
		const defaultLat = Number(body.dataset.defaultLat);
		const defaultLng = Number(body.dataset.defaultLng);
		const initialLat = body.dataset.lat === '' ? null : Number(body.dataset.lat);
		const initialLng = body.dataset.lng === '' ? null : Number(body.dataset.lng);
		const profileLat = body.dataset.profileLat === '' ? null : Number(body.dataset.profileLat);
		const profileLng = body.dataset.profileLng === '' ? null : Number(body.dataset.profileLng);
		const hasProfilePoint = profileLat !== null && profileLng !== null
			&& Number.isFinite(profileLat) && Number.isFinite(profileLng);
		const areaQuery = (body.dataset.areaQuery || '').trim();
		let marker = null;
		let areaLayer = null;
		let areaData = null;
		let areaLabel = '';
		let areaRequest = null;
		let userPicked = false;
		let confirming = false;

		const setHint = (text) => {
			if (hint) hint.textContent = text;
		};

		if (!window.L) {
			setHint('Peta tidak dapat dimuat.');
		} else {
			const hasPoint = initialLat !== null && initialLng !== null;
			const center = hasPoint ? [initialLat, initialLng] : [defaultLat, defaultLng];
			const map = window.L.map(mapEl, { scrollWheelZoom: false }).setView(center, hasPoint ? 16 : 12);
			// Scroll-zoom arms on interaction and disarms on any click outside the
			// map, so a wheel gesture aimed at the page still scrolls the page.
			// Capture phase is required: Leaflet stops propagation for clicks on
			// markers and controls, which would otherwise never reach the container.
			// Focus listeners also arm it, so a keyboard user gets it by tabbing in.
			const mapBox = map.getContainer();
			const armZoom = () => map.scrollWheelZoom.enable();
			const disarmZoom = () => map.scrollWheelZoom.disable();
			document.addEventListener('mousedown', (event) => {
				if (mapBox.contains(event.target)) {
					armZoom();
				} else {
					disarmZoom();
				}
			}, true);
			mapBox.addEventListener('focusin', armZoom);
			mapBox.addEventListener('focusout', (event) => {
				if (!mapBox.contains(event.relatedTarget)) disarmZoom();
			});

			window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
				maxZoom: 19,
				attribution: '&copy; OpenStreetMap',
			}).addTo(map);

			const inRing = (lng, lat, ring) => {
				let inside = false;
				for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
					const [xi, yi] = ring[i];
					const [xj, yj] = ring[j];
					if ((yi > lat) !== (yj > lat) && lng < ((xj - xi) * (lat - yi)) / (yj - yi) + xi) {
						inside = !inside;
					}
				}
				return inside;
			};

			const inPolygon = (lng, lat, rings) => {
				if (!Array.isArray(rings) || rings.length === 0 || !inRing(lng, lat, rings[0])) return false;
				return !rings.slice(1).some((hole) => inRing(lng, lat, hole));
			};

			const isInsideArea = (lat, lng) => {
				if (!areaData) return true;
				const { geojson, bounds } = areaData;
				if (geojson) {
					const polygons = geojson.type === 'Polygon' ? [geojson.coordinates] : geojson.coordinates;
					return polygons.some((rings) => inPolygon(lng, lat, rings));
				}
				if (Array.isArray(bounds) && bounds.length === 2) {
					return lat >= bounds[0][0] && lat <= bounds[1][0] && lng >= bounds[0][1] && lng <= bounds[1][1];
				}
				return true;
			};

			const areaHint = () => (areaLabel === ''
				? 'Titik temu belum ditentukan. Klik peta atau cari alamat untuk menandainya.'
				: 'Area penjual: ' + areaLabel + '. Klik peta atau cari alamat untuk menandai titik temu.');

			const clearPoint = () => {
				if (marker) {
					marker.remove();
					marker = null;
				}
				if (latInput) latInput.value = '';
				if (lngInput) lngInput.value = '';
				if (submitBtn) submitBtn.disabled = true;
				userPicked = false;
				if (areaLayer) {
					map.fitBounds(areaLayer.getBounds(), { padding: [16, 16], maxZoom: 16 });
				} else {
					map.setView([defaultLat, defaultLng], 12);
				}
				setHint(areaHint());
			};

			const applyPoint = (lat, lng, recenter) => {
				if (!marker) {
					marker = window.L.marker([lat, lng], { draggable: editable }).addTo(map);
					if (editable) {
						marker.on('dragend', () => {
							const point = marker.getLatLng();
							setPoint(point.lat, point.lng, false);
						});
					}
				} else {
					marker.setLatLng([lat, lng]);
				}
				if (recenter) map.setView([lat, lng], 16);
				if (editable) {
					if (latInput) latInput.value = String(lat);
					if (lngInput) lngInput.value = String(lng);
					if (submitBtn) submitBtn.disabled = false;
				}
				setHint('Titik temu: ' + lat.toFixed(5) + ', ' + lng.toFixed(5));
			};

			const setPoint = async (lat, lng, recenter) => {
				if (confirming) return;
				userPicked = true;
				if (areaRequest) {
					await areaRequest;
				}
				if (!isInsideArea(lat, lng)) {
					confirming = true;
					const result = await swal.fire({
						icon: 'warning',
						title: 'Titik di luar area',
						text: 'Titik yang kamu set berada di luar area daerah kamu. Yakin untuk melanjutkan?',
						showCancelButton: true,
						confirmButtonText: 'Ya, lanjutkan',
						cancelButtonText: 'Batal',
					});
					confirming = false;
					if (!result.isConfirmed) {
						clearPoint();
						return;
					}
				}
				applyPoint(lat, lng, recenter);
			};

			const drawArea = (data) => {
				areaData = { geojson: data.geojson || null, bounds: data.bounds || null };
				areaLabel = data.label || '';
				const style = { color: '#f59e0b', weight: 2, fillColor: '#f59e0b', fillOpacity: 0.15 };
				if (data.geojson) {
					areaLayer = window.L.geoJSON(data.geojson, { style, interactive: false }).addTo(map);
				} else if (Array.isArray(data.bounds) && data.bounds.length === 2) {
					areaLayer = window.L.rectangle(data.bounds, { ...style, interactive: false }).addTo(map);
				}
				if (!userPicked) {
					if (areaLayer) {
						map.fitBounds(areaLayer.getBounds(), { padding: [16, 16], maxZoom: 16 });
					} else {
						map.setView([data.lat, data.lng], 14);
					}
				}
			};

			const loadArea = () => {
				if (!userPicked) setHint('Memuat area penjual...');
				areaRequest = fetch(body.dataset.geocode + '?area=1&q=' + encodeURIComponent(areaQuery))
					.then((response) => (response.ok ? response.json() : Promise.reject(new Error('area'))))
					.then((data) => {
						drawArea(data);
						if (!userPicked) setHint(areaHint());
					})
					.catch(() => {
						if (!userPicked) setHint(areaHint());
					});
				return areaRequest;
			};

			if (hasPoint) {
				setPoint(initialLat, initialLng, true);
			} else if (editable && hasProfilePoint) {
				userPicked = true;
				applyPoint(profileLat, profileLng, true);
				setHint('Titik temu diisi otomatis dari lokasi profil kamu. Geser penanda atau klik peta untuk menyesuaikan.');
			} else {
				setHint('Titik temu belum ditentukan. Klik peta atau cari alamat untuk menandainya.');
			}

			if (editable && areaQuery !== '') {
				loadArea();
			}

			if (editable) {
				map.on('click', (event) => setPoint(event.latlng.lat, event.latlng.lng, false));

				/* ---- Current location ---- */
				document.getElementById('mapLocateBtn')?.addEventListener('click', () => {
					const onError = () => {
						swal.fire({
							icon: 'error',
							title: 'Lokasi tidak tersedia',
							text: 'Izinkan akses lokasi pada browser lalu coba lagi.',
							confirmButtonText: 'Mengerti',
						});
					};
					if (!navigator.geolocation) {
						onError();
						return;
					}
					navigator.geolocation.getCurrentPosition(
						(position) => {
							setPoint(position.coords.latitude, position.coords.longitude, true);
							setHint('Lokasi saat ini ditetapkan.');
						},
						onError,
						{ enableHighAccuracy: true, timeout: 8000 },
					);
				});

				/* ---- Address search ---- */
				const searchInput = document.getElementById('mapSearch');

				const runSearch = async () => {
					if (!searchInput) return;
					const query = searchInput.value.trim();
					if (query === '') {
						searchInput.focus();
						return;
					}
					setHint('Mencari alamat...');
					try {
						const response = await fetch(body.dataset.geocode + '?q=' + encodeURIComponent(query));
						if (!response.ok) throw new Error('geocode failed');
						const data = await response.json();
						if (!data || typeof data.lat !== 'number' || typeof data.lng !== 'number') {
							throw new Error('no result');
						}
						setPoint(data.lat, data.lng, true);
						setHint('Titik temu ditetapkan pada ' + data.label + '.');
					} catch (error) {
						setPoint(defaultLat, defaultLng, true);
						setHint('Alamat tidak dapat dicari. Titik dipindahkan ke lokasi contoh; klik peta untuk menyesuaikan.');
					}
				};

				document.getElementById('mapSearchBtn')?.addEventListener('click', runSearch);
				searchInput?.addEventListener('keydown', (event) => {
					if (event.key === 'Enter') {
						event.preventDefault();
						runSearch();
					}
				});
			}
		}
	}

	/* ---- Meeting point form ---- */
	const meetingForm = document.getElementById('meetingForm');
	meetingForm?.addEventListener('submit', (event) => {
		event.preventDefault();
		const latInput = document.getElementById('meetingLat');
		const lngInput = document.getElementById('meetingLng');
		if (!latInput || latInput.value === '' || !lngInput || lngInput.value === '') {
			swal.fire({
				icon: 'error',
				title: 'Titik temu belum ditentukan',
				text: 'Tandai lokasi pada peta, cari alamat, atau gunakan lokasi saat ini.',
				confirmButtonText: 'Mengerti',
			});
			return;
		}

		const lat = Number(latInput.value);
		const lng = Number(lngInput.value);
		swal.fire({
			icon: 'question',
			title: 'Simpan Titik Temu',
			text: 'Titik temu akan ditetapkan pada koordinat ' + lat.toFixed(5) + ', ' + lng.toFixed(5) + '. Lanjutkan?',
			showCancelButton: true,
			confirmButtonText: 'Ya, simpan',
		}).then((result) => {
			if (result.isConfirmed) HTMLFormElement.prototype.submit.call(meetingForm);
		});
	});

	/* ---- Cancel form ---- */
	const cancelForm = document.getElementById('cancelForm');
	cancelForm?.addEventListener('submit', (event) => {
		event.preventDefault();
		const reasonInput = document.getElementById('cancelReason');
		const reasonError = document.getElementById('cancelReasonError');
		const reason = reasonInput ? reasonInput.value.trim() : '';

		if (reason === '') {
			reasonError?.classList.add('d-block');
			reasonInput?.focus();
			return;
		}
		reasonError?.classList.remove('d-block');

		swal.fire({
			icon: 'question',
			title: 'Kirim Pembatalan',
			text: 'Transaksi akan dibatalkan dengan alasan: "' + reason + '".',
			showCancelButton: true,
			confirmButtonText: 'Ya, batalkan',
		}).then((result) => {
			if (result.isConfirmed) HTMLFormElement.prototype.submit.call(cancelForm);
		});
	});

	/* ---- Complete order form ---- */
	document.querySelectorAll('form[data-confirm-selesaikan]').forEach((form) => {
		form.addEventListener('submit', (event) => {
			event.preventDefault();
			swal.fire({
				icon: 'question',
				title: 'Selesaikan Pesanan',
				text: 'Pesanan ' + form.dataset.confirmSelesaikan + ' akan ditandai selesai. Lanjutkan?',
				showCancelButton: true,
				confirmButtonText: 'Ya, selesaikan',
			}).then((result) => {
				if (result.isConfirmed) HTMLFormElement.prototype.submit.call(form);
			});
		});
	});
})();
