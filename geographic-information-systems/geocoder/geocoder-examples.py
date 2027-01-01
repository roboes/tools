## Geocoder Examples
# Last update: 2024-03-12


"""About: Geocoder Examples."""


###############
# Initial Setup
###############

# Erase all declared global variables
globals().clear()


# Import packages
import os
import sys
from importlib.util import module_from_spec, spec_from_file_location

import overpy
import pandas as pd
from geopy.extra.rate_limiter import RateLimiter
from geopy.geocoders import Nominatim

# Import custom packages
sys.dont_write_bytecode = True

geocoder_functions_spec = spec_from_file_location(
    name='geocoder_functions',
    location=os.path.join(
        os.path.expanduser('~'),
        'Documents',
        'Tools',
        'geocoder',
        'geocoder.py',
    ),
)
if geocoder_functions_spec is None or geocoder_functions_spec.loader is None:
    raise ImportError('Could not load geocoder.py')

geocoder_functions = module_from_spec(geocoder_functions_spec)
geocoder_functions_spec.loader.exec_module(geocoder_functions)

df_concatenate = geocoder_functions.df_concatenate
geocoder = geocoder_functions.geocoder
geocoder_location_columns = geocoder_functions.geocoder_location_columns

# Delete objects
del geocoder_functions_spec, module_from_spec, spec_from_file_location, geocoder_functions


# Settings

## Geocoder
geolocator = Nominatim(
    domain='nominatim.openstreetmap.org',  # Public Nominatim instance
    scheme='https',
    user_agent='python-tools',
)
geocode = RateLimiter(
    func=geolocator.geocode,
    min_delay_seconds=(1 if geolocator.domain == 'nominatim.openstreetmap.org' else 0),
)
reverse = RateLimiter(
    func=geolocator.reverse,
    min_delay_seconds=(1 if geolocator.domain == 'nominatim.openstreetmap.org' else 0),
)


##########
# Geocoder
##########

# Create example DataFrame
df = pd.DataFrame(
    data=[
        [
            'de',
            'Germany',
            'Bavaria',
            'München',
            '85356',
            'Nordallee 25',
            'Munich International Airport',
        ],
    ],
    index=None,
    columns=[
        'address_country_codes_filter',
        'address_country',
        'address_state',
        'address_city',
        'address_postal_code',
        'address_street',
        'address_amenity',
    ],
    dtype='str',
)

# Create sample
# df = df.sample(n=1000, ignore_index=False)

# Import chunks where the geocoder has already been run and concatenate it with the original dataset
try:
    df = df_concatenate(
        df_original=df,
        df_new=pd.read_pickle(
            filepath_or_buffer=os.path.join(
                os.path.expanduser('~'),
                'Downloads',
                'df_geolocation_slice.pkl',
            ),
        ),
    )

except Exception:
    pass

# Run geocoder (structured query)
df_geo = geocoder(
    df=df,
    query_type='structured',
    chunk_size=50,
    filepath=os.path.join(
        os.path.expanduser('~'),
        'Downloads',
        'df_geolocation_slice.pkl',
    ),
    fillna='#',
    foreign_territories_mapping=False,
)
print(df_geo)

# Run geocoder (free-form query)
# df = df.assign(address_location=lambda row: row['address_country'].fillna(value='', axis=0) + ' ' + row['address_state'].fillna(value='', axis=0) + ' ' + row['address_city'].fillna(value='', axis=0) + ' ' + row['address_postal_code'].fillna(value='', axis=0) + ' ' + row['address_street'].fillna(value='', axis=0))

# df_geo = geocoder(df=df, query_type='free', chunk_size=50, filepath='df_geolocation_slice.pkl', fillna='#')
# print(df_geo)

df_geo = geocoder_location_columns(df_geo=df_geo)

# Test
# df_geo['location_geolocation'][0:1].values[0].raw

# Replace # by None
# df_geo = df_geo.assign(location_geolocation=lambda row: row['location_geolocation'].mask(row['location_geolocation'] == '#'))

# Split geolocation information into multiple location columns
# df_geo = geocoder_location_columns(df_geo=df_geo)


# Search - free-form query - https://nominatim.org/release-docs/latest/api/Search/#free-form-query
geolocation = geocode(
    query='Munich International Airport',
    exactly_one=True,
    addressdetails=True,
    extratags=False,
    namedetails=True,
    language='en',
    timeout=None,
)

print(geolocation.raw)


# Search - structured query - https://nominatim.org/release-docs/latest/api/Search/#structured-query
geolocation = geocode(
    query={
        'countrycodes': 'de',
        'country': 'Germany',
        'state': 'Bavaria',
        # 'county': ''
        'city': 'München',
        'postalcode': '85356',
        'street': 'Nordallee 25',
        'amenity': 'Munich International Airport',
    },
    exactly_one=True,
    addressdetails=True,
    extratags=False,
    namedetails=True,
    language='en',
    timeout=None,
)

print(geolocation.raw)


# Reverse geocoding - get geolocation given a latitude and longitude - https://github.com/openstreetmap/Nominatim/edit/master/docs/api/Reverse.md
geolocation = reverse(
    query=f'{48.3539}, {11.7785}',
    exactly_one=True,
    addressdetails=True,
    namedetails=True,
    language='en',
    timeout=None,
)

print(geolocation.raw)


# Overpass Turbo - https://overpass-turbo.eu
api = overpy.Overpass()
result = api.query(
    query="""
[out:json];
nwr["vity"="Freising"];
nwr["name"="Flughafen München"];
out;""",
)
