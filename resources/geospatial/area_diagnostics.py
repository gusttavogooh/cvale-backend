import json
import math
import re
import sqlite3
import sys
from collections.abc import Callable, Iterable
from contextlib import closing
from datetime import datetime, timezone
from pathlib import Path

import numpy
import shapely
from pyproj import Geod
from shapely.errors import GEOSException
from shapely.geometry import LinearRing, MultiPolygon, Point, Polygon, box
from shapely.geometry.base import BaseGeometry
from shapely.strtree import STRtree


GEOD = Geod(ellps="WGS84")
SRID_PREFIX = re.compile(r"^SRID\s*=", re.IGNORECASE)
SUPPORTED_SRID = re.compile(r"^SRID\s*=\s*([0-9]+)\s*;\s*", re.IGNORECASE)


def ring_area(ring: LinearRing) -> float:
    longitude, latitude = ring.xy
    area, _ = GEOD.polygon_area_perimeter(longitude, latitude)
    return abs(area)


def area_hectares(geometry: Polygon | MultiPolygon) -> float:
    polygons = [geometry] if isinstance(geometry, Polygon) else geometry.geoms
    return sum(
        ring_area(polygon.exterior)
        - sum(ring_area(ring) for ring in polygon.interiors)
        for polygon in polygons
    ) / 10_000.0


def validate_geometry(wkt: str) -> tuple[Polygon | MultiPolygon | None, float | None, str | None]:
    wkt = wkt.strip()
    if SRID_PREFIX.match(wkt):
        prefix = SUPPORTED_SRID.match(wkt)
        if prefix is None or prefix.group(1) != "4326":
            return None, None, "Sistema de coordenadas não suportado; use WGS84 (SRID 4326)."
        wkt = wkt[prefix.end():]

    try:
        geometry = shapely.from_wkt(wkt)
    except GEOSException:
        return None, None, "Não foi possível interpretar a geometria WKT."

    if not isinstance(geometry, (Polygon, MultiPolygon)) or geometry.is_empty:
        return None, None, "A geometria deve ser um polígono ou multipolígono não vazio."

    coordinates = shapely.get_coordinates(geometry)
    xmin, ymin, xmax, ymax = geometry.bounds
    if (
        not numpy.isfinite(coordinates).all()
        or xmin < -180
        or xmax > 180
        or ymin < -90
        or ymax > 90
        or xmax - xmin > 180
    ):
        return None, None, "Coordenadas fora de WGS84 ou geometria que cruza o antimeridiano."

    if not shapely.is_valid(geometry):
        return None, None, f"Topologia inválida: {shapely.is_valid_reason(geometry)}"

    geometry = shapely.force_2d(geometry)
    area = area_hectares(geometry)
    if not math.isfinite(area) or area <= 0:
        return None, None, "Não foi possível calcular uma área positiva para a geometria."

    return geometry, area, None


def calculate(geometries: list[str]) -> dict:
    plots = []
    valid_geometries: list[BaseGeometry] = []
    for wkt in geometries:
        geometry, area, reason = validate_geometry(wkt)
        if geometry is None:
            plots.append({"areaHa": None, "reason": reason, "point": None})
        else:
            valid_geometries.append(geometry)
            point = geometry.representative_point()
            plots.append({"areaHa": area, "reason": None, "point": [point.x, point.y]})

    union_area = None
    if plots and len(valid_geometries) == len(plots):
        union = shapely.union_all(valid_geometries)
        if not isinstance(union, (Polygon, MultiPolygon)):
            raise ValueError("A união não produziu uma geometria poligonal.")
        union_area = area_hectares(union)
        if not math.isfinite(union_area) or union_area <= 0:
            raise ValueError("A união não produziu uma área positiva e finita.")

    return {"plots": plots, "unionHa": union_area}


def unit_vector(position: tuple[float, float]) -> tuple[float, float, float]:
    longitude, latitude = map(math.radians, position)
    return (
        math.cos(latitude) * math.cos(longitude),
        math.cos(latitude) * math.sin(longitude),
        math.sin(latitude),
    )


def dot(left: tuple, right: tuple) -> float:
    return sum(a * b for a, b in zip(left, right, strict=True))


def cross(left: tuple, right: tuple) -> tuple[float, float, float]:
    return (
        left[1] * right[2] - left[2] * right[1],
        left[2] * right[0] - left[0] * right[2],
        left[0] * right[1] - left[1] * right[0],
    )


def angle(left: tuple, right: tuple) -> float:
    return math.atan2(math.hypot(*cross(left, right)), dot(left, right))


def segment_distance(location: tuple, start: tuple, end: tuple) -> float:
    normal = cross(start, end)
    normal_length = math.hypot(*normal)
    endpoint = min(angle(location, start), angle(location, end))
    if normal_length < 1e-14:
        return endpoint * 6371
    direction = tuple(value / normal_length for value in normal)
    projection = dot(location, direction)
    projected = tuple(value - projection * axis for value, axis in zip(location, direction, strict=True))
    projected_length = math.hypot(*projected)
    if projected_length < 1e-14:
        return endpoint * 6371
    closest = tuple(value / projected_length for value in projected)
    on_segment = angle(start, closest) + angle(closest, end) <= angle(start, end) + 1e-10
    return (min(endpoint, angle(location, closest)) if on_segment else endpoint) * 6371


def analyze_fires(
    areas: list[dict],
    features: Iterable[dict] | Callable[[list[Polygon | MultiPolygon]], Iterable[dict]],
    alert_sink: Callable[[dict], None] | None = None,
) -> dict:
    geometries: list[Polygon | MultiPolygon] = []
    records: list[dict] = []
    segments: list[list[tuple]] = []
    invalid_areas = []
    for area in areas:
        geometry, _, reason = validate_geometry(area["wkt"])
        if geometry is None:
            invalid_areas.append({"id": area["id"], "name": area["name"], "reason": reason})
            continue
        geometries.append(geometry)
        representative = geometry.representative_point()
        records.append({**area, "center": [representative.x, representative.y]})
        polygons = [geometry] if isinstance(geometry, Polygon) else geometry.geoms
        edges = []
        for polygon in polygons:
            for ring in [polygon.exterior, *polygon.interiors]:
                positions = [unit_vector((position[0], position[1])) for position in ring.coords]
                edges.extend(zip(positions, positions[1:]))
        segments.append(edges)
    tree = STRtree(geometries)
    alerts = []
    invalid_points = 0
    missing_times = 0
    angular = 15 / 6371
    latitude_delta = math.degrees(angular) + 1e-9
    fire_features = features(geometries) if callable(features) else features
    for feature in fire_features:
        coordinates = feature.get("geometry", {}).get("coordinates", [])
        properties = feature.get("properties", {})
        fire_id = properties.get("id", feature.get("id"))
        if (
            feature.get("geometry", {}).get("type") != "Point"
            or len(coordinates) < 2
            or any(
                isinstance(value, bool) or not isinstance(value, (int, float)) or not math.isfinite(value)
                for value in coordinates[:2]
            )
            or not -180 <= coordinates[0] <= 180
            or not -90 <= coordinates[1] <= 90
            or not isinstance(fire_id, (str, int))
            or isinstance(fire_id, bool)
            or not str(fire_id).strip()
        ):
            invalid_points += 1
            continue
        longitude, latitude = coordinates[:2]
        acquired = properties.get("acqDatetime")
        try:
            detection = datetime.fromisoformat(acquired) if isinstance(acquired, str) else None
            if detection is not None and detection.tzinfo is None:
                detection = None
        except ValueError:
            detection = None
        if detection is None:
            missing_times += 1
        latitude_radians = math.radians(latitude)
        longitude_delta = (
            180 if abs(latitude_radians) + angular >= math.pi / 2
            else math.degrees(math.asin(min(1, math.sin(angular) / math.cos(latitude_radians))))
        )
        west, east = longitude - longitude_delta, longitude + longitude_delta
        south, north = max(-90, latitude - latitude_delta), min(90, latitude + latitude_delta)
        windows = [box(max(-180, west), south, min(180, east), north)]
        if west < -180:
            windows.append(box(west + 360, south, 180, north))
        if east > 180:
            windows.append(box(-180, south, east - 360, north))
        candidates = set()
        for window in windows:
            candidates.update(tree.query(window).tolist())
        point = Point(longitude, latitude)
        location = unit_vector((longitude, latitude))
        for index in candidates:
            geometry = geometries[index]
            distance = 0.0 if geometry.covers(point) else min(
                segment_distance(location, start, end) for start, end in segments[index]
            )
            if distance > 15:
                continue
            area = records[index]
            alert = {
                "id": f"{area['id']}__{fire_id}",
                "vectorId": area["id"],
                "vectorName": area["name"],
                "vectorCenter": area["center"],
                "fireId": str(fire_id),
                "fireCenter": [longitude, latitude],
                "distanceKm": distance,
                "severity": "danger" if distance <= 5 else "high" if distance <= 10 else "warning",
            }
            if detection is not None:
                alert["acquiredAt"] = detection.astimezone(timezone.utc).isoformat().replace("+00:00", "Z")
            for key in ["satelliteGroup", "confidence"]:
                value = properties.get(key)
                if isinstance(value, (str, int, float)):
                    alert[key] = str(value)
            frp = properties.get("frp")
            if isinstance(frp, (int, float)) and not isinstance(frp, bool) and math.isfinite(frp) and frp >= 0:
                alert["frp"] = frp
            if alert_sink is None:
                alerts.append(alert)
            else:
                alert_sink(alert)
    alerts.sort(key=lambda alert: (alert["distanceKm"], alert["id"]))
    return {
        "alerts": alerts,
        "totalAreas": len(areas),
        "invalidAreas": len(invalid_areas),
        "invalidAreaDetails": invalid_areas,
        "invalidPoints": invalid_points,
        "missingDetectionTimes": missing_times,
        "geometryValidation": "topological",
    }


def snapshot_candidates(database: sqlite3.Connection, geometries: list[Polygon | MultiPolygon]) -> Iterable[dict]:
    if not geometries:
        return
    xmin = min(geometry.bounds[0] for geometry in geometries)
    ymin = min(geometry.bounds[1] for geometry in geometries)
    xmax = max(geometry.bounds[2] for geometry in geometries)
    ymax = max(geometry.bounds[3] for geometry in geometries)
    angular = 15 / 6371
    latitude_delta = math.degrees(angular) + 1e-9
    south, north = max(-90, ymin - latitude_delta), min(90, ymax + latitude_delta)
    # Invert the point-centered STRtree window without excluding edge candidates.
    latitude_radians = math.radians(max(abs(south), abs(north)))
    longitude_delta = (
        180 if latitude_radians + angular >= math.pi / 2
        else math.degrees(math.asin(min(1, math.sin(angular) / math.cos(latitude_radians)))) + 1e-9
    )
    west, east = xmin - longitude_delta, xmax + longitude_delta
    windows = [(max(-180, west), min(180, east))]
    if west < -180:
        windows.append((west + 360, 180))
    if east > 180:
        windows.append((-180, east - 360))
    longitude_filters = " OR ".join("longitude BETWEEN ? AND ?" for _ in windows)
    parameters = [south, north, *(value for window in windows for value in window)]
    for (payload,) in database.execute(
        f"SELECT payload FROM points WHERE latitude BETWEEN ? AND ? AND ({longitude_filters})", parameters
    ):
        yield json.loads(payload)


def analyze_fire_snapshot(areas: list[dict], points_database: str, alerts_database: str) -> dict:
    with (
        closing(sqlite3.connect(f"{Path(points_database).resolve().as_uri()}?mode=ro", uri=True)) as source,
        closing(sqlite3.connect(f"{Path(alerts_database).resolve().as_uri()}?mode=rw", uri=True)) as output,
    ):
        output.execute("PRAGMA journal_mode = MEMORY")
        output.execute("PRAGMA synchronous = OFF")

        def emit(alert: dict) -> None:
            output.execute(
                "INSERT INTO alerts (id, distance, payload) VALUES (?, ?, ?)",
                (alert["id"], alert["distanceKm"], json.dumps(alert, allow_nan=False, ensure_ascii=False)),
            )

        with output:
            result = analyze_fires(areas, lambda geometries: snapshot_candidates(source, geometries), emit)
        result["missingDetectionTimes"] = source.execute("SELECT COUNT(*) FROM points WHERE acquired = 0").fetchone()[0]
        return result


if __name__ == "__main__":
    payload = json.load(sys.stdin)
    if payload.get("operation") == "fire":
        result = analyze_fires(payload["areas"], payload["fires"])
    elif payload.get("operation") == "fire-snapshot":
        result = analyze_fire_snapshot(payload["areas"], payload["pointsDatabase"], payload["alertsDatabase"])
    else:
        result = calculate(payload["geometries"])
    json.dump(result, sys.stdout, allow_nan=False)
