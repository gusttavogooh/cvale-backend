from __future__ import annotations

import base64
import json
import math
import os
import re
import ssl
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
from collections import defaultdict
from contextlib import ExitStack
from datetime import datetime, timedelta, timezone
from typing import Any

import boto3
import certifi
import numpy as np
import rasterio
from affine import Affine
from botocore.config import Config
from botocore.exceptions import BotoCoreError, ClientError
from rasterio.enums import Resampling
from rasterio.errors import RasterioError
from rasterio.features import bounds as geometry_bounds
from rasterio.features import geometry_mask
from rasterio.io import MemoryFile
from rasterio.session import AWSSession
from rasterio.transform import GCPTransformer, from_bounds, xy
from rasterio.vrt import WarpedVRT
from rasterio.warp import reproject, transform, transform_geom

CATALOG = "https://stac.dataspace.copernicus.eu/v1"
S3_ENDPOINT = "https://eodata.dataspace.copernicus.eu"
COLLECTIONS = {
    "Sentinel2L2A": "sentinel-2-l2a",
    "Sentinel2L1C": "sentinel-2-l1c",
    "Sentinel1GRD": "sentinel-1-grd",
    "Landsat89L1": "landsat-c2-l1-oli-tirs",
}
MAX_INPUT = 8 * 1024 * 1024
MAX_METADATA = 2 * 1024 * 1024
MAX_PIXELS = 2400 * 2400
IDENTIFIER = re.compile(r"[A-Za-z0-9._:-]{1,256}\Z")


class RasterError(Exception):
    pass


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        raise RasterError("O catalogo redirecionou a consulta; nenhum dado foi processado.")


def object_value(value: object) -> dict[str, Any]:
    if not isinstance(value, dict):
        raise RasterError("Objeto de processamento invalido.")
    return value


def instant(value: object) -> datetime:
    if not isinstance(value, str):
        raise RasterError("Data de aquisicao ausente.")
    date = datetime.fromisoformat(value.replace("Z", "+00:00"))
    if date.tzinfo is None:
        raise RasterError("A data deve incluir fuso horario.")
    return date.astimezone(timezone.utc)


def iso(date: datetime) -> str:
    return date.isoformat(timespec="microseconds").replace("+00:00", "Z")


def finite(value: object) -> float:
    if isinstance(value, bool) or not isinstance(value, (int, float)) or not math.isfinite(value):
        raise RasterError("Parametro numerico invalido.")
    return float(value)


def s3_key(href: object) -> str:
    if not isinstance(href, str) or len(href) > 4096:
        raise RasterError("Referencia de banda invalida.")
    parsed = urllib.parse.urlsplit(href)
    if parsed.scheme != "s3" or parsed.netloc != "eodata" or parsed.query or parsed.fragment:
        raise RasterError("A banda nao pertence ao armazenamento oficial autorizado.")
    key = parsed.path.lstrip("/")
    if not key.startswith(("Sentinel-1/", "Sentinel-2/", "Landsat-8/", "Landsat-9/")):
        raise RasterError("Colecao S3 nao autorizada.")
    if any(part in ("", ".", "..") for part in key.split("/")) or any(c in key for c in "\\%\r\n\0"):
        raise RasterError("Caminho de banda invalido.")
    return key


def metadata_asset(item: dict[str, Any], name: str) -> dict[str, Any]:
    assets = object_value(item.get("assets"))
    asset = object_value(assets.get(name))
    s3_key(asset.get("href"))
    return asset


def band_asset(item: dict[str, Any], channel: str) -> dict[str, Any]:
    assets = object_value(item.get("assets"))
    if item["collection"] == COLLECTIONS["Sentinel2L2A"]:
        resolution = 10 if channel in ("B02", "B03", "B04", "B08") else 20
        names = [f"{channel}_{resolution}m"]
    elif item["collection"] == COLLECTIONS["Landsat89L1"]:
        names = [{"BQA": "qa_pixel", "QA_RADSAT": "qa_radsat"}.get(channel, channel.replace("B0", "B"))]
    elif item["collection"] == COLLECTIONS["Sentinel1GRD"]:
        names = [channel.lower()]
    else:
        names = [channel]
    for name in names:
        if name in assets:
            return metadata_asset(item, name)
    raise RasterError("O produto selecionado nao possui a banda necessaria.")


class Store:
    def __init__(self) -> None:
        access = os.environ.get("COPERNICUS_S3_ACCESS_KEY", "").strip()
        secret = os.environ.get("COPERNICUS_S3_SECRET_KEY", "").strip()
        if not access or not secret:
            raise RasterError("As credenciais S3 do CDSE nao foram configuradas no servidor.")
        self.session = boto3.Session(
            aws_access_key_id=access, aws_secret_access_key=secret, region_name="default"
        )
        self.s3 = self.session.client(
            "s3", endpoint_url=S3_ENDPOINT, verify=certifi.where(),
            config=Config(
                signature_version="s3v4", connect_timeout=5, read_timeout=15,
                retries={"total_max_attempts": 1}, proxies={}, s3={"addressing_style": "path"},
            ),
        )
        self.http = urllib.request.build_opener(
            urllib.request.ProxyHandler({}), NoRedirect(),
            urllib.request.HTTPSHandler(context=ssl.create_default_context(cafile=certifi.where())),
        )

    def environment(self):
        return rasterio.Env(
            AWSSession(self.session), AWS_S3_ENDPOINT="eodata.dataspace.copernicus.eu",
            AWS_VIRTUAL_HOSTING="FALSE", AWS_HTTPS="YES", GDAL_DISABLE_READDIR_ON_OPEN="EMPTY_DIR",
            GDAL_HTTP_MAX_RETRY=0, GDAL_HTTP_TIMEOUT=15, GDAL_HTTP_CONNECTTIMEOUT=5,
            GDAL_HTTP_PROXY="", CURL_CA_BUNDLE=certifi.where(), GDAL_NUM_THREADS="1",
            GDAL_CACHEMAX=64 * 1024 * 1024, CPL_VSIL_CURL_CACHE_SIZE=16 * 1024 * 1024,
        )

    def item(self, selected: dict[str, Any], product: str) -> dict[str, Any]:
        identifier = selected.get("id")
        if not isinstance(identifier, str) or not IDENTIFIER.fullmatch(identifier):
            raise RasterError("Identificador de produto invalido.")
        collection = COLLECTIONS[product]
        url = f"{CATALOG}/collections/{collection}/items/{urllib.parse.quote(identifier, safe='')}"
        with self.http.open(url, timeout=15) as response:
            raw = response.read(MAX_METADATA + 1)
        if len(raw) > MAX_METADATA:
            raise RasterError("Os metadados do produto excederam o limite.")
        item = object_value(json.loads(raw))
        properties = object_value(item.get("properties"))
        if item.get("id") != identifier or item.get("collection") != collection:
            raise RasterError("O catalogo retornou um produto diferente do selecionado.")
        if instant(properties.get("datetime")) != instant(selected.get("acquired")):
            raise RasterError("A aquisicao foi alterada no catalogo; refaca a busca.")
        return item

    def xml(self, href: str) -> ET.Element:
        result = self.s3.get_object(Bucket="eodata", Key=s3_key(href), Range=f"bytes=0-{MAX_METADATA}")
        stream = result["Body"]
        try:
            raw = stream.read(MAX_METADATA + 1)
        finally:
            stream.close()
        if len(raw) > MAX_METADATA:
            raise RasterError("A mascara ou calibracao excedeu o limite de metadados.")
        return ET.fromstring(raw)


class Grid:
    def __init__(self, request: dict[str, Any]) -> None:
        source = object_value(object_value(request.get("input")).get("bounds"))
        geometry = object_value(source.get("geometry"))
        if geometry.get("type") not in ("Polygon", "MultiPolygon"):
            raise RasterError("O processamento exige uma area poligonal.")
        crs = object_value(source.get("properties")).get("crs")
        self.crs = {
            "http://www.opengis.net/def/crs/EPSG/0/3857": "EPSG:3857",
            "EPSG:3857": "EPSG:3857", "EPSG:4326": "EPSG:4326",
            "http://www.opengis.net/def/crs/OGC/1.3/CRS84": "EPSG:4326",
        }.get(crs)
        if self.crs is None:
            raise RasterError("Projecao de processamento nao autorizada.")
        bbox = source.get("bbox", geometry_bounds(geometry))
        if not isinstance(bbox, (list, tuple)) or len(bbox) != 4:
            raise RasterError("Limites de processamento invalidos.")
        west, south, east, north = [finite(n) for n in bbox]
        if west >= east or south >= north:
            raise RasterError("A grade de processamento esta vazia.")
        if self.crs == "EPSG:3857" and max(abs(n) for n in (west, south, east, north)) > 20037509:
            raise RasterError("A grade excede a projecao permitida.")
        if self.crs == "EPSG:4326" and (abs(west) > 180 or abs(east) > 180 or abs(south) > 85.052 or abs(north) > 85.052):
            raise RasterError("A grade excede as coordenadas permitidas.")
        sizing = object_value(request.get("output") if request["operation"] == "render" else request.get("aggregation"))
        self.width = sizing.get("width")
        self.height = sizing.get("height")
        if self.width is None and self.height is None:
            self.width = math.ceil((east - west) / finite(sizing.get("resx")))
            self.height = math.ceil((north - south) / finite(sizing.get("resy")))
        if any(isinstance(n, bool) or not isinstance(n, int) or n < 1 or n > 2400 for n in (self.width, self.height)):
            raise RasterError("Dimensoes da grade invalidas.")
        if self.width * self.height > MAX_PIXELS:
            raise RasterError("A grade excedeu o limite de pixels.")
        self.transform = from_bounds(west, south, east, north, self.width, self.height)
        self.inside = geometry_mask(
            [geometry], out_shape=(self.height, self.width), transform=self.transform,
            invert=True, all_touched=False,
        )
        self.pixels = int(np.count_nonzero(self.inside))


def sample_asset(
    asset: dict[str, Any], grid: Grid, stack: ExitStack, index: int = 1,
    categorical: bool = False, source_crs: str | None = None,
    source_transform: Affine | None = None, source_nodata: int | None = None,
):
    source = stack.enter_context(rasterio.open("/vsis3/eodata/" + s3_key(asset.get("href"))))
    if source_transform is None and source.crs is None:
        gcps, crs = source.gcps
        if not gcps or not crs:
            raise RasterError("A banda nao fornece georreferencia verificavel.")
        values = np.full((grid.height, grid.width), np.nan, dtype=np.float32)
        reproject(
            source=rasterio.band(source, index), destination=values, gcps=gcps, src_crs=crs,
            dst_crs=grid.crs, dst_transform=grid.transform, src_nodata=source.nodata,
            dst_nodata=np.nan, resampling=Resampling.nearest if categorical else Resampling.bilinear,
            warp_mem_limit=64, num_threads=1,
        )
        return values, source
    options: dict[str, Any] = {}
    if source_crs is not None:
        options.update(src_crs=source_crs, src_transform=source_transform, src_nodata=source_nodata)
    view = stack.enter_context(WarpedVRT(
        source, crs=grid.crs, transform=grid.transform, width=grid.width, height=grid.height,
        dtype="float32", nodata=float("nan"),
        resampling=Resampling.nearest if categorical else Resampling.bilinear, **options,
    ))
    return view.read(index), source


def local_name(element: ET.Element) -> str:
    return element.tag.rsplit("}", 1)[-1]


def child_text(element: ET.Element, name: str) -> str:
    matches = [e.text for e in element.iter() if local_name(e) == name and e.text]
    if len(matches) != 1:
        raise RasterError("Metadados de qualidade ou calibracao incompletos.")
    return matches[0]


def l1c_quality(item: dict[str, Any], grid: Grid, store: Store, stack: ExitStack, allow_snow: bool = False):
    granule = metadata_asset(item, "granule_metadata")
    root = store.xml(granule["href"])
    masks = [e for e in root.iter() if local_name(e) == "MASK_FILENAME"]
    classified = [e for e in masks if e.get("type") == "MSK_CLASSI"]
    clouds = [e for e in masks if e.get("type") == "MSK_CLOUDS"]
    base = granule["href"].rsplit("/", 1)[0]
    if classified:
        reference = band_asset(item, "B02")
        crs = reference.get("proj:code")
        affine = reference.get("proj:transform")
        if not isinstance(crs, str) or not isinstance(affine, list) or len(affine) != 6:
            raise RasterError("A mascara L1C nao possui referencia espacial verificavel.")
        origin = Affine(*[finite(v) for v in affine])
        extent = Affine(60, 0, origin.c, 0, -60, origin.f)
        asset = {"href": base + "/QI_DATA/MSK_CLASSI_B00.jp2"}
        layers = [
            sample_asset(asset, grid, stack, i, True, crs, extent, 255)[0]
            for i in ((1, 2) if allow_snow else (1, 2, 3))
        ]
        return np.logical_and.reduce([np.isfinite(layer) & (layer == 0) for layer in layers])
    if not clouds:
        raise RasterError("O produto L1C nao fornece uma mascara de nuvens verificavel.")
    invalid = np.zeros((grid.height, grid.width), dtype=bool)
    for mask in clouds:
        filename = (mask.text or "").rsplit("/", 1)[-1]
        if not re.fullmatch(r"MSK_CLOUDS_[A-Za-z0-9_.-]+\.gml", filename):
            raise RasterError("Referencia de mascara L1C invalida.")
        document = store.xml(base + "/QI_DATA/" + filename)
        projection = next((e.get("srsName") for e in document.iter() if e.get("srsName")), None)
        polygons = []
        for polygon in document.iter():
            if local_name(polygon) != "Polygon":
                continue
            rings = []
            for positions in polygon.iter():
                if local_name(positions) == "posList" and positions.text:
                    values = [float(v) for v in positions.text.split()]
                    if len(values) < 8 or len(values) % 2:
                        raise RasterError("A mascara vetorial de nuvens esta invalida.")
                    rings.append(list(zip(values[::2], values[1::2])))
            if rings:
                if not projection:
                    raise RasterError("A mascara de nuvens nao informa sua projecao.")
                polygons.append(transform_geom(projection, grid.crs, {"type": "Polygon", "coordinates": rings}))
        if polygons:
            invalid |= geometry_mask(polygons, out_shape=invalid.shape, transform=grid.transform, invert=True)
    return ~invalid


def interpolate_calibration(root: ET.Element, rows, columns):
    vectors = []
    for vector in root.iter("calibrationVector"):
        line = float(child_text(vector, "line"))
        pixels = np.fromstring(child_text(vector, "pixel"), sep=" ")
        values = np.fromstring(child_text(vector, "sigmaNought"), sep=" ")
        if not math.isfinite(line) or len(pixels) < 2 or len(pixels) != len(values) or not np.all(np.isfinite(pixels)) or np.any(np.diff(pixels) <= 0):
            raise RasterError("A calibracao do radar possui vetores invalidos.")
        if not np.all(np.isfinite(values)) or np.any(values <= 0):
            raise RasterError("A calibracao do radar possui valores invalidos.")
        vectors.append((line, pixels, values))
    if len(vectors) < 2 or len(vectors) > 2048:
        raise RasterError("A calibracao sigma0 do radar esta incompleta.")
    vectors.sort(key=lambda v: v[0])
    lines = np.array([v[0] for v in vectors])
    if np.any(np.diff(lines) <= 0):
        raise RasterError("A calibracao do radar repete linhas.")
    lower = np.clip(np.searchsorted(lines, rows, side="right") - 1, 0, len(vectors) - 2)
    result = np.empty(rows.shape, dtype=np.float64)
    for position in np.unique(lower):
        use = lower == position
        first, last = vectors[position], vectors[position + 1]
        fraction = np.clip((rows[use] - first[0]) / (last[0] - first[0]), 0, 1)
        result[use] = np.interp(columns[use], first[1], first[2]) * (1 - fraction) + np.interp(
            columns[use], last[1], last[2]
        ) * fraction
    return result


def radar_power(item: dict[str, Any], channel: str, grid: Grid, store: Store, stack: ExitStack):
    values, source = sample_asset(band_asset(item, channel), grid, stack, categorical=True)
    gcps, crs = source.gcps
    if not gcps or not crs:
        raise RasterError("O produto radar nao fornece os pontos de geolocalizacao exigidos.")
    row_grid, column_grid = np.indices(values.shape)
    xs, ys = xy(grid.transform, row_grid.ravel(), column_grid.ravel())
    longitude, latitude = transform(grid.crs, crs, xs, ys)
    with GCPTransformer(gcps, tps=False) as mapper:
        rows, columns = mapper.rowcol(longitude, latitude, op=np.floor)
    coefficients = interpolate_calibration(
        store.xml(metadata_asset(item, "schema-calibration-" + channel.lower())["href"]),
        np.asarray(rows), np.asarray(columns),
    ).reshape(values.shape)
    return np.square(values.astype(np.float64) / coefficients)


def scene_values(item: dict[str, Any], settings: dict[str, Any], grid: Grid, store: Store):
    channels = settings.get("channels")
    if not isinstance(channels, list) or not 1 <= len(channels) <= 3 or not all(isinstance(c, str) for c in channels):
        raise RasterError("Canais de processamento invalidos.")
    with ExitStack() as stack:
        if item["collection"] == COLLECTIONS["Sentinel1GRD"]:
            arrays = [radar_power(item, channel, grid, store, stack) for channel in channels]
            valid = grid.inside & np.logical_and.reduce([np.isfinite(a) & (a > 0) for a in arrays])
            return arrays, valid
        arrays = []
        valid = grid.inside.copy()
        for channel in channels:
            asset = band_asset(item, channel)
            raw, _ = sample_asset(asset, grid, stack)
            valid &= np.isfinite(raw) & (raw != asset.get("nodata", 0))
            scale = finite(asset.get("raster:scale"))
            offset = finite(asset.get("raster:offset"))
            reflectance = raw.astype(np.float64) * scale + offset
            if item["collection"] == COLLECTIONS["Landsat89L1"]:
                elevation = finite(object_value(item["properties"]).get("view:sun_elevation"))
                if not 0 < elevation <= 90:
                    raise RasterError("A elevacao solar Landsat nao permite calcular reflectancia.")
                reflectance /= math.sin(math.radians(elevation))
            valid &= np.isfinite(reflectance) & (reflectance >= 0)
            arrays.append(reflectance)
        if settings.get("kind") is not None:
            if item["collection"] == COLLECTIONS["Sentinel2L2A"]:
                quality, _ = sample_asset(band_asset(item, "SCL"), grid, stack, categorical=True)
                excluded = [0, 1, 3, 8, 9, 10] + ([] if settings["kind"] == "ndsi" else [11])
                valid &= np.isfinite(quality) & (quality == np.rint(quality)) & (quality >= 0) & (quality <= 11) & ~np.isin(quality, excluded)
            elif item["collection"] == COLLECTIONS["Sentinel2L1C"]:
                valid &= l1c_quality(item, grid, store, stack, settings["kind"] == "ndsi")
            else:
                quality, _ = sample_asset(band_asset(item, "BQA"), grid, stack, categorical=True)
                saturation, _ = sample_asset(band_asset(item, "QA_RADSAT"), grid, stack, categorical=True)
                known = np.isfinite(quality) & (quality >= 0) & (quality <= 65535) & (quality == np.rint(quality))
                flags = np.where(known, quality, 63).astype(np.uint16)
                valid &= known & ((flags & 63) == 0) & (saturation == 0)
        return arrays, valid


def normalized_index(arrays: list, valid):
    if len(arrays) != 2:
        raise RasterError("O indice exige duas bandas espectrais.")
    denominator = arrays[0] + arrays[1]
    valid = valid & (denominator > 0)
    values = np.divide(arrays[0] - arrays[1], denominator, out=np.zeros_like(denominator), where=valid)
    valid &= np.isfinite(values) & (values >= -1) & (values <= 1)
    return values, valid


def rgba(arrays: list, valid, settings: dict[str, Any], radar: bool):
    output = np.zeros((4, *valid.shape), dtype=np.uint8)
    if radar:
        contrasted = [np.clip((10 * np.log10(np.maximum(a, 1e-30)) + 25) / 25, 0, 1) for a in arrays]
        colors = [contrasted[0]] * 3 if len(arrays) == 1 else [
            contrasted[0], contrasted[1], np.clip(contrasted[0] - contrasted[1], 0, 1)
        ]
    elif settings.get("kind") is not None:
        values, valid = normalized_index(arrays, valid)
        classes = settings.get("classes")
        if not isinstance(classes, list) or not 1 <= len(classes) <= 16:
            raise RasterError("A legenda do indice esta incompleta.")
        edge = -1.0
        for entry in classes:
            entry = object_value(entry)
            lower, upper = finite(entry.get("min")), finite(entry.get("max"))
            color = entry.get("color")
            if lower != edge or upper <= lower or upper > 1:
                raise RasterError("As faixas da legenda estao inconsistentes.")
            edge = upper
            if not isinstance(color, str) or re.fullmatch(r"#[0-9a-fA-F]{6}", color) is None:
                raise RasterError("Cor de legenda invalida.")
            selected = valid & (values >= lower) & ((values < upper) | ((upper == 1) & (values == 1)))
            for band in range(3):
                output[band, selected] = int(color[1 + band * 2:3 + band * 2], 16)
        if edge != 1:
            raise RasterError("A legenda nao cobre o intervalo do indice.")
        output[3, valid] = 255
        return output
    else:
        if len(arrays) != 3:
            raise RasterError("A composicao optica exige tres bandas.")
        colors = [np.clip(a * 2.5, 0, 1) for a in arrays]
        if settings.get("tone") is True:
            colors = [np.power(a, 0.8) for a in colors]
    for band, color in enumerate(colors):
        output[band] = np.rint(np.where(valid, color, 0) * 255).astype(np.uint8)
    output[3, valid] = 255
    return output


def describe_samples(values, valid, grid: Grid) -> dict[str, Any]:
    samples = values[valid]
    result: dict[str, Any] = {
        "sampleCount": grid.width * grid.height,
        "noDataCount": grid.width * grid.height - int(samples.size),
    }
    if samples.size:
        percentiles = np.percentile(samples, [5, 25, 50, 75, 95])
        result.update(
            mean=float(np.mean(samples, dtype=np.float64)), min=float(np.min(samples)), max=float(np.max(samples)),
            stDev=float(np.std(samples, dtype=np.float64)),
            percentiles={str(k): float(v) for k, v in zip([5, 25, 50, 75, 95], percentiles)},
        )
    return result


def process(request: dict[str, Any]) -> dict[str, Any]:
    if request.get("version") != 1 or request.get("operation") not in ("render", "statistics", "health"):
        raise RasterError("Operacao orbital nao autorizada.")
    if request["operation"] == "health":
        with rasterio.Env() as environment:
            drivers = environment.drivers()
        return {"ready": "JP2OpenJPEG" in drivers and "GTiff" in drivers and "PNG" in drivers, "rasterio": rasterio.__version__}
    product = request.get("product")
    if product not in COLLECTIONS:
        raise RasterError("Produto orbital nao autorizado.")
    source = object_value(request.get("input"))
    scenes = source.get("scenes")
    if not isinstance(scenes, list) or len(scenes) > 2000:
        raise RasterError("A consulta nao possui produtos autorizados para processar.")
    if request["operation"] == "render" and len(scenes) != 1:
        raise RasterError("A imagem deve corresponder a um unico produto selecionado.")
    settings = object_value(request.get("settings"))
    grid = Grid(request)
    store = Store()
    with store.environment():
        if request["operation"] == "render":
            item = store.item(object_value(scenes[0]), product)
            arrays, valid = scene_values(item, settings, grid, store)
            pixels = rgba(arrays, valid, settings, product == "Sentinel1GRD")
            with MemoryFile() as memory:
                with memory.open(
                    driver="PNG", width=grid.width, height=grid.height, count=4, dtype="uint8",
                    transform=grid.transform, crs=grid.crs,
                ) as target:
                    target.write(pixels)
                image = memory.read()
            return {"png": base64.b64encode(image).decode("ascii"), "validPixels": int(np.count_nonzero(pixels[3])), "sceneId": item["id"]}
        aggregation = object_value(request.get("aggregation"))
        period = object_value(aggregation.get("timeRange"))
        start, end = instant(period.get("from")), instant(period.get("to"))
        daily = aggregation.get("daily") is True
        if start >= end or (end - start).total_seconds() > 402 * 86400:
            raise RasterError("O periodo da serie excede o limite permitido.")
        groups: dict[str, list[dict[str, Any]]] = defaultdict(list)
        for selected in scenes:
            selected = object_value(selected)
            date = instant(selected.get("acquired"))
            if date < start or date >= end:
                raise RasterError("Uma aquisicao esta fora do periodo autorizado.")
            groups[date.date().isoformat() if daily else "selected"].append(selected)
        checkpoint = object_value(request.get("checkpoint", {}))
        completed = object_value(checkpoint.get("completedDays", {}))
        entries = checkpoint.get("data", [])
        output_key = request.get("outputKey", "index")
        if output_key not in ("index", "ndvi"):
            raise RasterError("Saida estatistica invalida.")
        radar = product == "Sentinel1GRD"
        if radar and settings.get("kind") != "radar":
            raise RasterError("A estatistica radar exige bandas de potencia VV e VH.")
        fields = ["vv", "vh", "rvi"] if radar else [output_key]
        if not isinstance(entries, list) or len(entries) != len(completed):
            raise RasterError("O progresso da serie esta inconsistente.")
        expected = {day: sorted(s["id"] for s in group) for day, group in groups.items()}
        if any(day not in expected or identifiers != expected[day] for day, identifiers in completed.items()):
            raise RasterError("O catalogo mudou durante o processamento da serie.")
        dates = [object_value(object_value(entry).get("interval")).get("from", "")[:10] for entry in entries]
        if sorted(dates) != sorted(completed):
            raise RasterError("Os intervalos salvos da serie estao inconsistentes.")
        budget = request.get("budgetSeconds")
        if budget is not None and (not daily or not 0 <= finite(budget) <= 30):
            raise RasterError("Orcamento de processamento invalido.")
        started = time.monotonic()
        for day in sorted(groups):
            if day in completed:
                continue
            chosen = sorted(groups[day], key=lambda s: (s.get("cloud_cover") if s.get("cloud_cover") is not None else 100, s["id"]))
            combined = {name: np.zeros((grid.height, grid.width), dtype=np.float64) for name in fields}
            usable = np.zeros((grid.height, grid.width), dtype=bool)
            for selected in chosen:
                item = store.item(selected, product)
                arrays, valid = scene_values(item, settings, grid, store)
                if radar:
                    if len(arrays) != 2:
                        raise RasterError("A estatistica radar exige VV e VH da mesma aquisicao.")
                    denominator = arrays[0] + arrays[1]
                    valid &= denominator > 0
                    values = {
                        "vv": arrays[0], "vh": arrays[1],
                        "rvi": np.divide(4 * arrays[1], denominator, out=np.zeros_like(denominator), where=valid),
                    }
                else:
                    index_values, valid = normalized_index(arrays, valid)
                    values = {output_key: index_values}
                available = valid & ~usable
                for name in fields:
                    combined[name][available] = values[name][available]
                usable |= available
            first = datetime.fromisoformat(day).replace(tzinfo=timezone.utc) if daily else start
            last = first + timedelta(days=1) if daily else end
            entries.append({
                "interval": {"from": iso(first), "to": iso(last)},
                "outputs": {name: {"bands": {"B0": {"stats": describe_samples(combined[name], usable, grid)}}} for name in fields},
            })
            completed[day] = expected[day]
            if budget is not None and time.monotonic() - started >= budget and len(completed) < len(groups):
                return {
                    "status": "PROCESSING", "geometryPixelCount": grid.pixels, "data": entries,
                    "completedDays": completed, "completedScenes": sum(len(ids) for ids in completed.values()),
                    "totalScenes": len(scenes),
                }
        return {"status": "OK", "geometryPixelCount": grid.pixels, "data": entries}


def main() -> None:
    try:
        raw = sys.stdin.buffer.read(MAX_INPUT + 1)
        if len(raw) > MAX_INPUT:
            raise RasterError("A solicitacao excede o limite de entrada.")
        request = object_value(json.loads(raw))
        result = process(request)
        sys.stdout.write(json.dumps(result, allow_nan=False, separators=(",", ":")))
    except RasterError as error:
        sys.stderr.write(json.dumps({"error": str(error)}, ensure_ascii=True))
        raise SystemExit(2)
    except (ClientError, BotoCoreError, RasterioError, urllib.error.URLError, ET.ParseError, OSError, ValueError, TypeError, KeyError) as error:
        sys.stderr.write(json.dumps({"error": "Falha na leitura ou no processamento das bandas CDSE.", "type": type(error).__name__}))
        raise SystemExit(3)


if __name__ == "__main__":
    main()
